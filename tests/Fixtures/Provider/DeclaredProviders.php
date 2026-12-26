<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Fixtures\Provider;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Tests\Fixtures\CollectedLog;

/** Declares the classes a test names, instead of those of the application, and builds them too. */
final class DeclaredProviders extends ClassDiscovery implements ContainerInterface
{
    public readonly LlmProviderRegistry $registry;

    public readonly CollectedLog $log;

    /** How many times the classes were looked for. */
    public int $looked = 0;

    /** Why they cannot be looked for now; null = they can. */
    public ?string $fails = null;

    /** @var array<string, string> class that does not load => the file it is in */
    public array $dropped = [];

    /**
     * @param array<string, ?object> $built class => what the container has for it; null = it cannot be built
     * @param bool $inContainer false: as `system:doctor` makes it, which gives it neither a container nor a logger
     */
    public function __construct(private readonly array $built, bool $inContainer = true)
    {
        $this->registry = new LlmProviderRegistry();
        $this->log = new CollectedLog();
        foreach (['discovery' => $this] + ($inContainer ? ['container' => $this, 'logger' => $this->log] : []) as $name => $part) {
            (new \ReflectionProperty($this->registry, $name))->setValue($this->registry, $part);
        }
    }

    public function findClassesWithAttribute(string $attributeClass): array
    {
        $this->looked++;

        return $this->fails === null ? array_keys($this->built) : throw new \RuntimeException($this->fails);
    }

    public function unloadableClasses(): array
    {
        return array_map(static fn (string $file): string => 'Class "Gone" not found', $this->dropped);
    }

    public function getClassMap(): array
    {
        /** @var array<class-string, string> $files */
        $files = $this->dropped;

        return $files;
    }

    public function get(string $id): object
    {
        return $this->built[$id] ?? throw new \RuntimeException('ACME_URL is a list');
    }

    public function has(string $id): bool
    {
        return isset($this->built[$id]);
    }
}
