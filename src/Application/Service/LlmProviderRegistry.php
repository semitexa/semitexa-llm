<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Llm\Application\Service\Connection\UnavailableProvider;
use Semitexa\Llm\Attribute\AsLlmProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Model\LlmProviderType;

/**
 * The model providers by name: every class with #[AsLlmProvider], whichever package it comes from.
 *
 * A wrong declaration fails its own name and no other, and is said wherever that name is asked for (a class the
 * container cannot build is another matter: the application does not start with one, as with any service). A name two
 * classes claim is neither's: were the later one to win, a package could be handed the key of a provider it is not.
 */
#[AsService]
final class LlmProviderRegistry
{
    private const NAME = '/^[a-z][a-z0-9_]{0,31}$/D';

    #[InjectAsReadonly]
    protected ClassDiscovery $discovery;

    #[InjectAsReadonly]
    protected ContainerInterface $container;

    #[InjectAsReadonly]
    protected LoggerInterface $logger;

    /** @var array<string, class-string<LlmProviderInterface>>|null name => class, those that can be asked; null = not read yet */
    private ?array $classes = null;

    /** @var array<string, string> name => why nobody is asked under it */
    private array $broken = [];

    /** @var list<string> */
    private array $faults = [];

    /** Why the classes could not be looked for the last time; null when they were found, or nobody has asked. */
    private ?string $unread = null;

    /** @var array<string, LlmProviderInterface> */
    #[WorkerState('Filled by of() alone, for a test or a program without the container; empty in an application.')]
    private array $given = [];

    /**
     * These and no others, each under its name: for a test, or a program without the container.
     *
     * @param array<string, LlmProviderInterface> $providers
     */
    public static function of(array $providers): self
    {
        $registry = new self();
        $registry->given = $providers;
        $registry->classes = array_map(static fn (LlmProviderInterface $provider): string => $provider::class, $providers);

        return $registry;
    }

    /** The one `LLM_BACKEND` names; `local` when it is unset or names nobody, which the log and `system:doctor` say. */
    public function ofSettings(): string
    {
        $name = self::setting();

        return $this->isDeclared($name) ? $name : LlmBackend::Local->value;
    }

    /** `LLM_BACKEND` as it is written; '' when it is unset. */
    public static function setting(): string
    {
        return (string) Environment::getEnvValue('LLM_BACKEND');
    }

    /** The model that picks a tool or classifies on provider $name; the plain LLM_DECIDER_MODEL is of the one LLM_BACKEND names. Null = the provider's own. */
    public function deciderModelOf(string $name): ?string
    {
        foreach (['LLM_DECIDER_MODEL_' . strtoupper($name), ...($name === $this->ofSettings() ? ['LLM_DECIDER_MODEL'] : [])] as $setting) {
            $model = trim((string) Environment::getEnvValue($setting));
            if ($model !== '') {
                return $model;
            }
        }

        return null;
    }

    /** The provider called $name. When there is none to ask, one that fails each call and says why. */
    public function get(string $name): LlmProviderInterface
    {
        $problem = $this->problemOf($name);
        if ($problem !== null) {
            return new UnavailableProvider($problem, $name);
        }
        $class = $this->classes()[$name];
        try {
            $provider = $this->given[$name] ?? $this->container->get($class);
            if ($provider instanceof LlmProviderInterface) {
                return $provider;
            }
            $why = 'the container has something else for this class: ' . get_debug_type($provider);
        } catch (\Throwable $e) {
            $why = $e::class . ': ' . $e->getMessage();
        }
        if (isset($this->logger)) {
            $this->logger->error('llm.provider_not_built', ['provider' => $name, 'class' => $class, 'error' => $why]);
        }

        return new UnavailableProvider(sprintf('The model provider "%s" (%s) could not be built; the log says why.', $name, $class), $name);
    }

    /** Why nobody can be asked under $name; null when somebody can. */
    public function problemOf(string $name): ?string
    {
        return isset($this->classes()[$name]) ? null
            : $this->broken[$name] ?? $this->unread ?? sprintf('No installed package has a model provider "%s".', $name);
    }

    /** Whether a class claims $name, be it in vain. While that cannot be told, yes: a no would put somebody else in its place. */
    public function isDeclared(string $name): bool
    {
        return isset($this->classes()[$name]) || isset($this->broken[$name]) || $this->unread !== null;
    }

    /** @return list<string> the names that can be asked for */
    public function names(): array
    {
        $names = array_keys($this->classes());
        sort($names);

        return $names;
    }

    /** @return list<LlmProviderType> the kinds of provider a connection can be made to, by title */
    public function types(): array
    {
        $types = [];
        foreach ($this->classes() as $class) {
            if (is_a($class, SupportsConnectionsInterface::class, true)) {
                $types[] = $class::type();
            }
        }
        usort($types, static fn (LlmProviderType $one, LlmProviderType $other): int => strcasecmp($one->title, $other->title));

        return $types;
    }

    /** @return list<string> what is wrong with the declared providers, each a sentence */
    public function faults(): array
    {
        $this->classes();

        return $this->unread !== null ? [$this->unread] : $this->faults;
    }

    /** @return array<string, class-string<LlmProviderInterface>> */
    private function classes(): array
    {
        return $this->classes ?? $this->read();
    }

    /** @return array<string, class-string<LlmProviderInterface>> */
    private function read(): array
    {
        try {
            $discovery = isset($this->discovery) ? $this->discovery : new ClassDiscovery();
            $declared = $discovery->findClassesWithAttribute(AsLlmProvider::class);
            $dropped = self::dropped($discovery);
        } catch (\Throwable $e) {
            // Not "there are none", and not for good: the next question looks again. A worker told to leave stops half way.
            $this->unread = 'The model providers could not be looked for: ' . $e->getMessage();

            return [];
        }
        $claims = $classes = $broken = $faults = [];
        sort($declared);
        foreach ($declared as $class) {
            try {
                $claims[self::nameOf($class)][] = $class;
            } catch (\Throwable $e) {
                $faults[] = $class . ' cannot be a model provider: ' . $e->getMessage();
            }
        }
        foreach ($dropped as $class => $why) {
            $faults[] = $class . ' cannot be a model provider: ' . $why;
        }
        foreach ($claims as $name => $claimants) {
            $name = (string) $name;
            $class = $claimants[0];
            if (count($claimants) === 1 && preg_match(self::NAME, $name) === 1 && is_a($class, LlmProviderInterface::class, true) && self::goesBy($name, $class)) {
                $classes[$name] = $class;
                continue;
            }
            $broken[$name] = $faults[] = match (true) {
                count($claimants) > 1 => sprintf('More than one class is the model provider "%s", so none of them is asked: %s.', $name, implode(', ', $claimants)),
                preg_match(self::NAME, $name) !== 1 => sprintf('The model provider "%s" (%s) has a name that is not a lower-case letter followed by lower-case letters, digits and _, 32 in all at most.', $name, $class),
                !is_a($class, LlmProviderInterface::class, true) => sprintf('The model provider "%s" (%s) does not implement %s.', $name, $class, LlmProviderInterface::class),
                default => sprintf('The model provider "%s" (%s) does not give this name in its type(), so no connection would lead to it.', $name, $class),
            };
        }
        if ($faults !== [] && isset($this->logger)) {
            $this->logger->error('llm.providers_declared_wrongly', ['faults' => $faults]);
        }
        $setting = self::setting();
        if ($setting !== '' && !isset($classes[$setting]) && !isset($broken[$setting]) && isset($this->logger)) {
            $this->logger->warning('llm.unknown_backend', ['LLM_BACKEND' => $setting, 'used' => LlmBackend::Local->value]);
        }

        // At once, and last: reading the classes loads files, and another coroutine may ask meanwhile.
        [$this->broken, $this->faults, $this->unread, $this->classes] = [$broken, $faults, null, $classes];

        return $classes;
    }

    /**
     * The providers that are missing from the list because their class does not load. Any other class that does
     * not is no matter of the providers: a package may hold one for another package the project does not have.
     *
     * @return array<string, string> class => why it was not loaded
     */
    private static function dropped(ClassDiscovery $discovery): array
    {
        $unloadable = $discovery->unloadableClasses();
        $files = $unloadable === [] ? [] : $discovery->getClassMap();

        return array_filter($unloadable, static function (string $class) use ($files): bool {
            $file = $files[$class] ?? '';
            $source = is_file($file) ? file_get_contents($file) : false;

            return $source === false || stripos($source, 'AsLlmProvider') !== false; // PHP does not mind the case either
        }, ARRAY_FILTER_USE_KEY);
    }

    private static function nameOf(string $class): string
    {
        $attributes = class_exists($class) ? (new \ReflectionClass($class))->getAttributes(AsLlmProvider::class) : [];

        return $attributes === [] ? throw new \LogicException('it cannot be loaded.') : $attributes[0]->newInstance()->name;
    }

    /** @param class-string<LlmProviderInterface> $class */
    private static function goesBy(string $name, string $class): bool
    {
        try {
            return !is_a($class, SupportsConnectionsInterface::class, true) || $class::type()->name === $name;
        } catch (\Throwable) {
            return false;
        }
    }
}
