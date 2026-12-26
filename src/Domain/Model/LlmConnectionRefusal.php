<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Model;

use Semitexa\Llm\Domain\Enum\LlmFailure;

/** Why a provider does not take a connection, and the model it was asked for then. */
final readonly class LlmConnectionRefusal
{
    public function __construct(
        public string $model,
        public LlmFailure $failure,
    ) {}
}
