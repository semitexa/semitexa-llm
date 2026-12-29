<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Enum;

/** Whether a provider of the settings is asked now. */
enum LlmStanding: string
{
    case InUse = 'in_use';
    /** Asked when the one before it fails. */
    case Reserve = 'reserve';
    /** The settings name it, and something else is asked instead: a stored connection, or it lacks a setting. */
    case Unused = 'unused';
}
