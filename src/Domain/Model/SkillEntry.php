<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Model;

use Semitexa\Llm\Domain\Enum\AiArgumentPolicy;
use Semitexa\Llm\Domain\Enum\AiConfirmationMode;
use Semitexa\Llm\Domain\Enum\AiExecutionKind;
use Semitexa\Llm\Domain\Enum\AiRiskLevel;

final readonly class SkillEntry
{
    /**
     * @param string $name
     * @param string $sourceCommand
     * @param string $summary
     * @param string $useWhen
     * @param string $avoidWhen
     * @param AiRiskLevel $riskLevel
     * @param AiConfirmationMode $confirmation
     * @param bool $supportsDryRun
     * @param AiArgumentPolicy $argumentPolicy
     * @param array<string, array{type: string, required: bool, description: string}> $inputs
     * @param list<string> $channels
     * @param AiExecutionKind $executionKind
     */
    public function __construct(
        public string $name,
        public ?string $sourceCommand,
        public string $summary,
        public string $useWhen,
        public string $avoidWhen,
        public AiRiskLevel $riskLevel,
        public AiConfirmationMode $confirmation,
        public bool $supportsDryRun,
        public AiArgumentPolicy $argumentPolicy,
        public array $inputs,
        public array $channels,
        public AiExecutionKind $executionKind,
        /**
         * FQCN of a non-command {@see \Semitexa\Llm\Domain\Contract\InvocableSkillInterface}
         * skill. Null for console/command skills (which carry sourceCommand instead).
         */
        public ?string $skillClass = null,
        /** UI-skill: icon shown in Focus / launchers (null for non-UI skills). */
        public ?string $icon = null,
        /** UI-skill: entry route whose GET response renders inside the dialog. */
        public ?string $entry = null,
        /** MCP's title: a short name for people. Null for a skill declared with #[AsAiSkill]. */
        public ?string $title = null,
        /**
         * MCP's hints. A tool declared with #[AsTool] says them; for an
         * #[AsAiSkill] they come from its risk level (see fromRisk()).
         *
         * @var array{readOnly: bool, destructive: bool, idempotent: bool, openWorld: bool}|null
         */
        public ?array $hints = null,
    ) {}

    /**
     * The risk level a tool's hints stand for: destructive and idempotent is
     * medium (a clear, a reset), destructive alone is high, anything else low.
     * It is the inverse of fromRisk(), so a skill moved from #[AsAiSkill] keeps
     * the level it had. For display only: nothing gates on it; confirmation
     * and the hints are what a caller acts on.
     */
    public static function riskOf(bool $destructive, bool $idempotent): AiRiskLevel
    {
        return match (true) {
            $destructive && $idempotent => AiRiskLevel::Medium,
            $destructive => AiRiskLevel::High,
            default => AiRiskLevel::Low,
        };
    }

    /**
     * MCP's hints for an #[AsAiSkill] risk level. Read-only is never assumed:
     * a low-risk skill may still change something.
     *
     * @return array{readOnly: bool, destructive: bool, idempotent: bool, openWorld: bool}
     */
    public static function fromRisk(AiRiskLevel $risk): array
    {
        return [
            'readOnly' => false,
            'destructive' => $risk !== AiRiskLevel::Low,
            'idempotent' => $risk === AiRiskLevel::Medium,
            'openWorld' => true,
        ];
    }

    /**
     * A UI-skill raises a persistent interactive dialog surface (Focus), rather
     * than returning one-shot output. Marked by the `'ui'` channel.
     */
    public function isUi(): bool
    {
        return in_array('ui', $this->channels, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'source_command' => $this->sourceCommand,
            'summary' => $this->summary,
            'use_when' => $this->useWhen,
            'avoid_when' => $this->avoidWhen,
            'risk_level' => $this->riskLevel->value,
            'confirmation' => $this->confirmation->value,
            'supports_dry_run' => $this->supportsDryRun,
            'argument_policy' => $this->argumentPolicy->value,
            'inputs' => $this->inputs,
            'channels' => $this->channels,
            'execution_kind' => $this->executionKind->value,
            'skill_class' => $this->skillClass,
            'icon' => $this->icon,
            'entry' => $this->entry,
            'is_ui' => $this->isUi(),
            'title' => $this->title,
            'hints' => $this->hints,
        ];
    }
}
