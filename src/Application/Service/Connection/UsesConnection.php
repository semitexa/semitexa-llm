<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Connection;

use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Model\LlmConnection;

/**
 * What every provider does alike with a stored connection: the address, the key
 * and the models come from it instead of .env. The limits (timeouts, retries)
 * stay those of .env.
 *
 * @phpstan-require-implements SupportsConnectionsInterface
 */
trait UsesConnection
{
    /** Clone-only, as the limits are: the provider the worker shares keeps its .env settings. */
    // @phpstan-ignore semitexa.workerServiceConnectionHandle (says how to reach a provider, is no live handle, and is set on a clone alone)
    protected ?LlmConnection $connection = null;

    public function withConnection(LlmConnection $connection): static
    {
        $c = clone $this;
        $c->connection = $connection;
        // Not the address of .env: a connection says all of where its key goes.
        $c->baseUrl = rtrim($connection->address !== '' ? $connection->address : self::type()->address, '/');
        $c->model = $connection->models[0];

        return $c;
    }

    public function connectionMark(): string
    {
        return $this->connection?->mark() ?? '';
    }

    public function healthCheck(): bool
    {
        return $this->refusal() === null;
    }

    /** Through a connection only the models it names are asked for: a decider or a route of .env may name others. */
    private function mayAsk(string $model): bool
    {
        return $this->connection === null || in_array($model, $this->connection->models, true);
    }

    /** What an error says when there is no key: the setting, or the connection by its name. */
    private function keyIsMissing(string $setting): string
    {
        return $this->connection === null
            ? $setting . ' is not configured'
            : 'The connection "' . $this->connection->name . '" has no key that can be used.';
    }
}
