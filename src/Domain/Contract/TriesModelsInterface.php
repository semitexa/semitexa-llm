<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Contract;

use Semitexa\Llm\Domain\Enum\LlmFailure;

/**
 * A provider that cannot tell for free whether a key and a model are good, and has to ask the model something.
 *
 * {@see SupportsConnectionsInterface::refusal()} may be asked before every call, so it stays free and quick, and
 * says what it can. A trial is made once for each model, before a connection is stored or put to use
 * ({@see \Semitexa\Llm\Application\Service\LlmProviderResolver::check()}), and may cost a few tokens.
 */
interface TriesModelsInterface
{
    /** Why the provider would not serve $model; null = it just did. */
    public function trial(string $model): ?LlmFailure;
}
