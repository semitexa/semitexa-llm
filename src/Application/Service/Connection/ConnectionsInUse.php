<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Connection;

use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Domain\Contract\LlmConnectionSourceInterface;
use Semitexa\Llm\Domain\Model\LlmConnection;

/**
 * The stored connections as one call found them. A call reads them once and asks here from then on: read a second
 * time half way through, a source that had just failed could say "none", and the settings' key would answer.
 */
final readonly class ConnectionsInUse
{
    /** The kind of the one that stands for connections which could not be read. */
    public const UNREADABLE = '?';

    /** @param list<LlmConnection> $connections best first */
    private function __construct(private array $connections, private LlmProviderRegistry $providers) {}

    public static function read(?LlmConnectionSourceInterface $source, LlmProviderRegistry $providers, ?LoggerInterface $logger): self
    {
        try {
            return new self($source?->connections() ?? [], $providers);
        } catch (\Throwable $e) {
            // Not an empty list: whose key would answer then, nobody could say.
            $logger?->error('llm.connections_unreadable', ['error' => $e::class . ': ' . $e->getMessage()]);

            return new self([new LlmConnection('', self::UNREADABLE, '', [''], owner: '')], $providers);
        }
    }

    /**
     * The one that serves $provider, or whatever is in use when none is named; null = the settings' provider does.
     * A site with a connection of its own stays with it even when none is of that kind.
     */
    public function serving(?string $provider): ?LlmConnection
    {
        foreach ($this->connections as $connection) {
            if ($provider === null || $connection->provider === $provider) {
                return $connection;
            }
        }

        return ($this->connections[0]->owner ?? null) !== null ? $this->connections[0] : null;
    }

    /**
     * Whether the one in use serves every route, whatever the route names: a site's own has no reserve behind it,
     * and one of a kind nobody here can be asked for must not be passed over.
     */
    public function serveAlone(): bool
    {
        return $this->connections !== [] && ($this->connections[0]->owner !== null || $this->kind() === null);
    }

    /** Whom route $name asks first because the one in use has a model of its own for it: `<kind>:<model>`; null when it has none. */
    public function memberFor(string $name): ?string
    {
        $model = $this->connections === [] ? null : $this->connections[0]->routes[$name] ?? null;

        return $model === null || $this->kind() === null ? null : $this->kind() . ':' . $model;
    }

    /** The kind of the one in use; null when there is none, or it is of a kind nobody here can be asked for. */
    public function kind(): ?string
    {
        $kind = $this->connections[0]->provider ?? '';

        return $this->providers->problemOf($kind) === null ? $kind : null;
    }
}
