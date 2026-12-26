<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Contract;

use Semitexa\Llm\Domain\Model\LlmConnection;

/**
 * Where connections to model providers are kept while the application runs,
 * instead of in its .env. Bind one with
 * `#[SatisfiesServiceContract(of: LlmConnectionSourceInterface::class)]`;
 * LlmProviderResolver asks it at each use, so a change is in use at once.
 */
interface LlmConnectionSourceInterface
{
    /**
     * What the site at hand is served by, the one in use first: its own
     * connections, or the platform's when it has none. Never both: a site with
     * one of its own is told when that fails, and is not moved to the
     * platform's key. An empty list leaves it to .env.
     *
     * Throw when they cannot be read: the call then fails and says so, while an
     * empty list would quietly use another key. Asked often: keep it cheap.
     *
     * @return list<LlmConnection>
     */
    public function connections(): array;
}
