<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Connection;

use Semitexa\Core\Environment;
use Semitexa\Llm\Application\Service\LlmRoutes;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\NamesMissingSettingsInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Enum\LlmStanding;
use Semitexa\Llm\Domain\Model\LlmSettingsProvider;

/** The providers of the settings as they are found one by one, each once, whatever asks for it. */
final class SettingsProviders
{
    /** @var array<string, array{provider: LlmProviderInterface, models: list<string>, standing: LlmStanding, missing: list<string>}> by its name */
    private array $found = [];

    /** @param list<string> $routes those whose settings are looked at */
    public function __construct(private readonly array $routes) {}

    /**
     * @param LlmProviderInterface $provider on the model it is asked for
     * @param string $decider the model it is asked for to pick a tool, the same or a cheaper one
     * @return bool whether it can answer, as far as its settings say
     */
    public function add(string $name, LlmProviderInterface $provider, string $decider, LlmStanding $standing): bool
    {
        if ($provider instanceof UnavailableProvider) {
            return false;
        }
        $missing = $provider instanceof NamesMissingSettingsInterface ? $provider->missingSettings() : [];
        $known = $this->found[$name] ?? ['provider' => $provider, 'models' => [], 'standing' => LlmStanding::Unused, 'missing' => $missing];
        $models = array_filter([...$known['models'], $provider->model(), $decider], static fn (string $model): bool => $model !== '');
        $this->found[$name] = [
            'provider' => $provider,
            'models' => array_values(array_unique($models)),
            'standing' => $missing === [] && self::rank($standing) < self::rank($known['standing']) ? $standing : $known['standing'],
            // A route may name the model that the settings do not.
            'missing' => array_values(array_intersect($known['missing'], $missing)),
        ];

        return $missing === [];
    }

    /** @return list<LlmSettingsProvider> those in use first */
    public function all(): array
    {
        $all = [];
        $isHidden = $this->isOllamaNobodysChoice();
        foreach ($this->found as $name => ['provider' => $provider, 'models' => $models, 'standing' => $standing, 'missing' => $missing]) {
            if ($name === LlmBackend::Local->value && $isHidden) {
                continue;
            }
            $type = $provider instanceof SupportsConnectionsInterface ? $provider::type() : null;
            $address = self::address($provider->baseUrl());
            $all[] = new LlmSettingsProvider($name, $type->title ?? ucfirst($provider->name()), $address === $type?->address ? '' : $address, $models, $standing, $missing);
        }
        usort($all, static fn (LlmSettingsProvider $one, LlmSettingsProvider $other): int => self::rank($one->standing) <=> self::rank($other->standing));

        return $all;
    }

    /**
     * An Ollama beside the application is asked first where LLM_BACKEND names nobody; whether there is one, nobody has
     * said. It is told of when something stands behind it or beside it, which would seem to answer alone otherwise.
     */
    private function isOllamaNobodysChoice(): bool
    {
        $local = LlmBackend::Local->value;
        if (trim((string) Environment::getEnvValue('LLM_BASE_URL') . (string) Environment::getEnvValue('LLM_MODEL')) !== '') {
            return false;
        }
        foreach (['LLM_BACKEND', 'LLM_FALLBACK', ...array_map(LlmRoutes::settingOf(...), $this->routes)] as $setting) {
            if (preg_match('/(^|,)\s*' . $local . '\s*(:|,|$)/i', (string) Environment::getEnvValue($setting)) === 1) {
                return false;
            }
        }

        return count($this->found) === 1 || ($this->found[$local]['standing'] ?? null) === LlmStanding::Unused;
    }

    private static function rank(LlmStanding $standing): int
    {
        return (int) array_search($standing, LlmStanding::cases(), true);
    }

    /** Where it is, without what an address can carry of a secret: a name with a password, a query. */
    private static function address(string $address): string
    {
        $parts = parse_url($address);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . rtrim($parts['path'] ?? '', '/');
    }
}
