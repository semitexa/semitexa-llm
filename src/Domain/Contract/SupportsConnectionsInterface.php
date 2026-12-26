<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Contract;

use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmProviderType;

/** A provider that can be reached through a stored connection, not only by its .env settings. */
interface SupportsConnectionsInterface
{
    public static function type(): LlmProviderType;

    /** This provider at the connection's address, with its key, on its first model. */
    public function withConnection(LlmConnection $connection): static;

    /** The mark of the connection it was given ({@see LlmConnection::mark()}); '' with its .env settings. */
    public function connectionMark(): string;

    /**
     * Why it would not serve $model, or the model it is on; null when it does.
     * One free request: nothing is generated. What is left on the account a
     * provider tells only of a real call.
     */
    public function refusal(?string $model = null): ?LlmFailure;
}
