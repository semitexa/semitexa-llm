<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Contract;

/** A provider that can say, without asking anybody, what it still needs from the settings (.env). */
interface NamesMissingSettingsInterface
{
    /** @return list<string> the names of the settings that it cannot be asked without and that are empty, such as ANTHROPIC_API_KEY */
    public function missingSettings(): array;
}
