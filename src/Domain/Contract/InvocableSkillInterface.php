<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Contract;

/**
 * A non-console Skill: a class carrying `#[AsAiSkill(name: ..., channels: [...])]`
 * WITHOUT `#[AsCommand]`, executed directly by {@see \Semitexa\Llm\Application\Service\SkillExecutor}
 * instead of through the Symfony console.
 *
 * This is the seam that lifts the historical `#[AsCommand]`-only constraint
 * (concept §9.1): web/service capabilities become first-class Skills the planner
 * can propose and the loop can run on a non-`console` channel.
 */
/**
 * @deprecated since 2026-12: implement {@see \Semitexa\Core\Tool\ToolInterface} and declare
 *             #[AsTool] (semitexa/core). A skill that is also on the 'ui' channel keeps
 *             #[AsAiSkill] until llm reads #[AsApp]: 'ui' is not a tool surface, and
 *             a tool declaring it is left out whole. Read for two releases, then removed.
 */
interface InvocableSkillInterface
{
    /**
     * Run the skill and return its textual output (the Observe payload).
     * Throw to signal failure — the executor maps it to a non-zero exit code.
     *
     * @param array<string, scalar|null> $arguments validated against the skill's argument policy
     */
    public function invoke(array $arguments): string;
}
