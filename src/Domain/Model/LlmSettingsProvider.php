<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Model;

use Semitexa\Llm\Domain\Enum\LlmStanding;

/** A provider that is reached by the settings (.env), as it may be shown to a person: nothing here is, or holds, a key. */
final readonly class LlmSettingsProvider
{
    public function __construct(
        /** The name it is asked by, as LLM_BACKEND has it. */
        public string $name,
        public string $title,
        /** '' = its own public one, or none is set; with `…` in it, a part was left out, for it may be a secret. */
        public string $address,
        /** @var list<string> those it is asked for, the main one first; [] when the settings name none */
        public array $models,
        public LlmStanding $standing,
        /** @var list<string> names of the settings it cannot answer without and that are empty; one in use that lacks some only picks tools */
        public array $missing,
    ) {}
}
