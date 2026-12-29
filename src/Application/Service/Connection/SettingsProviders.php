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

    /** `https`, whom to call it by, a host with a port, a path and what follows it; the second and the last are never said. */
    private const PLAIN_ADDRESS = '~^(?<scheme>https?://)([^/?#]*@)?(?<site>([a-z0-9._-]+|\[[0-9a-f:.]+\])(:\d{1,5})?)(?<path>(/[^?#]*)?)(?<rest>([?#].*)?)$~is';

    /** Of an address only these parts of the path are said: any other may be a key. */
    private const PLAIN_PATH = '~^(/(v\d{1,2}(alpha|beta)?\d?|api|openai|ollama|inference|compatible-mode))*/?$~';

    /** @param list<string> $routes those whose settings are looked at */
    public function __construct(private readonly array $routes, private readonly bool $hasStored) {}

    /** @return list<string>|null names of the settings it cannot be asked without and that are empty; null = nothing would help */
    public static function missingOf(LlmProviderInterface $provider): ?array
    {
        return match (true) {
            $provider instanceof UnavailableProvider => null,
            $provider instanceof NamesMissingSettingsInterface => $provider->missingSettings(),
            default => [],
        };
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->found);
    }

    /**
     * @param LlmProviderInterface $provider on the model it is asked for
     * @param bool $picksTool whether it is asked to pick a tool; to answer otherwise, which is added first
     */
    public function add(string $name, LlmProviderInterface $provider, LlmStanding $standing, bool $picksTool): void
    {
        $missing = self::missingOf($provider);
        if ($missing === null) {
            return;
        }
        $known = $this->found[$name] ?? ['provider' => $provider, 'models' => [], 'standing' => LlmStanding::Unused, 'missing' => $missing];
        $models = array_filter([...$known['models'], $provider->model()], static fn (string $model): bool => trim($model) !== '');
        $this->found[$name] = [
            'provider' => $provider,
            'models' => array_values(array_unique($models)),
            'standing' => $missing === [] && self::rank($standing) < self::rank($known['standing']) ? $standing : $known['standing'],
            // A route may name the model that the settings do not. One for tools alone answers nobody.
            'missing' => $picksTool ? $known['missing'] : array_values(array_intersect($known['missing'], $missing)),
        ];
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
            $address = trim($provider->baseUrl());
            $all[] = new LlmSettingsProvider($name, $type->title ?? ucfirst($provider->name()), $address === $type?->address ? '' : self::address($address), $models, $standing, $missing);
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

        // Beside a stored connection it is asked only where somebody chose it.
        return ($this->found[$local]['standing'] ?? null) === LlmStanding::Unused || (count($this->found) === 1 && !$this->hasStored);
    }

    private static function rank(LlmStanding $standing): int
    {
        return (int) array_search($standing, LlmStanding::cases(), true);
    }

    /** Where it is, without what an address can carry of a secret: a name with a password, a key in the path, a query. */
    private static function address(string $address): string
    {
        if ($address === '') {
            return '';
        }
        // One that is not read as it was meant (an `@` left over, a `&` behind the host) may have the secret in any part of it.
        if (preg_match(self::PLAIN_ADDRESS, $address, $parts) !== 1 || preg_match('/@|%40/', $parts['path'] . $parts['rest']) === 1) {
            return '…';
        }

        return $parts['scheme'] . $parts['site'] . (preg_match(self::PLAIN_PATH, $parts['path']) === 1 ? rtrim($parts['path'], '/') : '/…');
    }
}
