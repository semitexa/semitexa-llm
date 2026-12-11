<?php

declare(strict_types=1);

/*
 * The agent layer moved to semitexa/assistant (tk-llm-assistant-package-split):
 * the planner, skills, personas and conversations. For one release an old
 * Semitexa\\Llm name still resolves, to its new Semitexa\\Assistant class:
 * semitexa/llm requires semitexa/assistant for that release, so a project that
 * only requires llm (apartments) gets the classes the aliases point at. Use the
 * new names; the aliases and that require are removed in the release after.
 *
 * In bootstrap/, outside src/, so class discovery never reads a class twice.
 */
spl_autoload_register(static function (string $class): void {
    /** @var array<string, class-string> $moved */
    static $moved = [
        'Semitexa\\Llm\\Application\\Console\\Command\\AiAssistantCommand' => 'Semitexa\\Assistant\\Application\\Console\\Command\\AiAssistantCommand',
        'Semitexa\\Llm\\Application\\Console\\Command\\AiSkillsCommand' => 'Semitexa\\Assistant\\Application\\Console\\Command\\AiSkillsCommand',
        'Semitexa\\Llm\\Application\\Prompt\\ConversationSummaryPrompt' => 'Semitexa\\Assistant\\Application\\Prompt\\ConversationSummaryPrompt',
        'Semitexa\\Llm\\Application\\Prompt\\PlannerJsonPrompt' => 'Semitexa\\Assistant\\Application\\Prompt\\PlannerJsonPrompt',
        'Semitexa\\Llm\\Application\\Prompt\\PlannerToolPrompt' => 'Semitexa\\Assistant\\Application\\Prompt\\PlannerToolPrompt',
        'Semitexa\\Llm\\Application\\Service\\ConversationSession' => 'Semitexa\\Assistant\\Application\\Service\\ConversationSession',
        'Semitexa\\Llm\\Application\\Service\\ConversationSummarizer' => 'Semitexa\\Assistant\\Application\\Service\\ConversationSummarizer',
        'Semitexa\\Llm\\Application\\Service\\PersonaRegistry' => 'Semitexa\\Assistant\\Application\\Service\\PersonaRegistry',
        'Semitexa\\Llm\\Application\\Service\\Persona\\FrameworkPersona' => 'Semitexa\\Assistant\\Application\\Service\\Persona\\FrameworkPersona',
        'Semitexa\\Llm\\Application\\Service\\Planner' => 'Semitexa\\Assistant\\Application\\Service\\Planner',
        'Semitexa\\Llm\\Application\\Service\\PlannerToolSchema' => 'Semitexa\\Assistant\\Application\\Service\\PlannerToolSchema',
        'Semitexa\\Llm\\Application\\Service\\SkillExecutor' => 'Semitexa\\Assistant\\Application\\Service\\SkillExecutor',
        'Semitexa\\Llm\\Application\\Service\\SkillRegistry' => 'Semitexa\\Assistant\\Application\\Service\\SkillRegistry',
        'Semitexa\\Llm\\Application\\Service\\TenantSkillScope' => 'Semitexa\\Assistant\\Application\\Service\\TenantSkillScope',
        'Semitexa\\Llm\\Attribute\\AsAiPersona' => 'Semitexa\\Assistant\\Attribute\\AsAiPersona',
        'Semitexa\\Llm\\Attribute\\AsAiSkill' => 'Semitexa\\Assistant\\Attribute\\AsAiSkill',
        'Semitexa\\Llm\\Domain\\Contract\\AiPersonaInterface' => 'Semitexa\\Assistant\\Domain\\Contract\\AiPersonaInterface',
        'Semitexa\\Llm\\Domain\\Contract\\InvocableSkillInterface' => 'Semitexa\\Assistant\\Domain\\Contract\\InvocableSkillInterface',
        'Semitexa\\Llm\\Domain\\Enum\\AiArgumentPolicy' => 'Semitexa\\Assistant\\Domain\\Enum\\AiArgumentPolicy',
        'Semitexa\\Llm\\Domain\\Enum\\AiConfirmationMode' => 'Semitexa\\Assistant\\Domain\\Enum\\AiConfirmationMode',
        'Semitexa\\Llm\\Domain\\Enum\\AiExecutionKind' => 'Semitexa\\Assistant\\Domain\\Enum\\AiExecutionKind',
        'Semitexa\\Llm\\Domain\\Enum\\AiRiskLevel' => 'Semitexa\\Assistant\\Domain\\Enum\\AiRiskLevel',
        'Semitexa\\Llm\\Domain\\Enum\\PlannerResponseType' => 'Semitexa\\Assistant\\Domain\\Enum\\PlannerResponseType',
        'Semitexa\\Llm\\Domain\\Model\\ExecutionResult' => 'Semitexa\\Assistant\\Domain\\Model\\ExecutionResult',
        'Semitexa\\Llm\\Domain\\Model\\PlannerResponse' => 'Semitexa\\Assistant\\Domain\\Model\\PlannerResponse',
        'Semitexa\\Llm\\Domain\\Model\\ScopedSkillManifest' => 'Semitexa\\Assistant\\Domain\\Model\\ScopedSkillManifest',
        'Semitexa\\Llm\\Domain\\Model\\SkillEntry' => 'Semitexa\\Assistant\\Domain\\Model\\SkillEntry',
        'Semitexa\\Llm\\Domain\\Model\\SkillManifest' => 'Semitexa\\Assistant\\Domain\\Model\\SkillManifest',
        'Semitexa\\Llm\\Domain\\Model\\SkillScope' => 'Semitexa\\Assistant\\Domain\\Model\\SkillScope',
        'Semitexa\\Llm\\Exception\\PolicyViolationException' => 'Semitexa\\Assistant\\Exception\\PolicyViolationException',
    ];
    $target = $moved[$class] ?? null;
    if ($target !== null && (class_exists($target) || interface_exists($target) || enum_exists($target))) {
        class_alias($target, $class);
    }
});
