<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use ReflectionClass;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolRegistry;
use Semitexa\Llm\Domain\Enum\AiConfirmationMode;
use Semitexa\Llm\Domain\Enum\AiExecutionKind;
use Semitexa\Llm\Attribute\AsAiSkill;
use Semitexa\Llm\Domain\Contract\InvocableSkillInterface;
use Semitexa\Llm\Domain\Model\SkillEntry;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Llm\Domain\Model\SkillManifest;
use Semitexa\Llm\Domain\Enum\AiArgumentPolicy;
use Symfony\Component\Console\Command\Command;

final class SkillRegistry
{
    public function __construct(
        private ?ClassDiscovery $classDiscovery = null,
        private ?LoggerInterface $logger = null,
    ) {}

    public function buildManifest(): SkillManifest
    {
        return $this->buildManifestFromClasses(self::skillClasses($this->classDiscovery()));
    }

    /**
     * Every class an agent may call: #[AsTool] (core) and the deprecated
     * #[AsAiSkill] it replaces.
     *
     * @return list<class-string>
     */
    public static function skillClasses(ClassDiscovery $discovery): array
    {
        /** @var list<class-string> $classes */
        $classes = array_values(array_unique(array_merge(
            $discovery->findClassesWithAttribute(AsTool::class),
            $discovery->findClassesWithAttribute(AsAiSkill::class),
        )));

        return $classes;
    }

    /**
     * @param list<class-string> $classes
     */
    public function buildManifestFromClasses(array $classes): SkillManifest
    {
        $entries = [];
        foreach ($classes as $className) {
            $entry = $this->buildEntry($className);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        usort($entries, static fn(SkillEntry $a, SkillEntry $b): int => strcmp($a->name, $b->name));

        return new SkillManifest(
            artifact: 'semitexa.ai-skills/v1',
            generatedAt: (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            skills: $entries,
        );
    }

    private function buildEntry(string $className): ?SkillEntry
    {
        try {
            $ref = new ReflectionClass($className);

            $toolAttrs = $ref->getAttributes(AsTool::class);
            if ($toolAttrs !== []) {
                return $this->toolEntry($ref, $toolAttrs[0]->newInstance());
            }

            $skillAttrs = $ref->getAttributes(AsAiSkill::class);
            if ($skillAttrs === []) {
                return null;
            }

            /** @var AsAiSkill $skill */
            $skill = $skillAttrs[0]->newInstance();
            if (!$skill->resolvedAllowed) {
                return null;
            }

            $inputs = $this->buildInputs($ref, $skill);

            $commandAttrs = $ref->getAttributes(AsCommand::class);
            if ($commandAttrs !== []) {
                /** @var AsCommand $commandAttr */
                $commandAttr = $commandAttrs[0]->newInstance();

                return new SkillEntry(
                    name: $commandAttr->name,
                    sourceCommand: $commandAttr->name,
                    summary: $skill->summary ?? $commandAttr->description ?? '',
                    useWhen: $skill->useWhen ?? '',
                    avoidWhen: $skill->avoidWhen ?? '',
                    riskLevel: $skill->resolvedRiskLevel,
                    confirmation: $skill->resolvedConfirmation,
                    supportsDryRun: $skill->supportsDryRun,
                    argumentPolicy: $skill->resolvedArgumentPolicy,
                    inputs: $inputs,
                    channels: $skill->resolvedChannels,
                    executionKind: $skill->resolvedExecutionKind,
                    skillClass: null,
                    icon: $skill->icon,
                    entry: $skill->entry,
                    hints: SkillEntry::fromRisk($skill->resolvedRiskLevel),
                );
            }

            // Non-command skill: lifts the #[AsCommand]-only constraint. Needs an
            // explicit name and either an InvocableSkillInterface (it executes) or the
            // 'ui' channel (a UI-skill that opens a dialog instead of executing).
            $isUi = in_array('ui', $skill->resolvedChannels, true);
            if ($skill->name === null) {
                return null;
            }
            $invocable = $ref->implementsInterface(InvocableSkillInterface::class);

            if (!$isUi && !$invocable) {
                return null;
            }

            // A UI skill opens a window; it has nothing to run. Declaring it on
            // an executable channel too puts it in that channel's manifest,
            // where the planner may propose it and SkillExecutor then fails to
            // invoke what does not implement the interface — a proposal the
            // executor refuses, which is the shape the scoped manifest exists
            // to prevent. Thrown so the drop is logged with the class name.
            if ($isUi && !$invocable && array_diff($skill->resolvedChannels, ['ui']) !== []) {
                throw new \ValueError(
                    'A UI skill that does not implement InvocableSkillInterface may declare only the '
                    . "'ui' channel; got: " . implode(', ', $skill->resolvedChannels) . '.',
                );
            }

            return new SkillEntry(
                name: $skill->name,
                sourceCommand: null,
                summary: $skill->summary ?? '',
                useWhen: $skill->useWhen ?? '',
                avoidWhen: $skill->avoidWhen ?? '',
                riskLevel: $skill->resolvedRiskLevel,
                confirmation: $skill->resolvedConfirmation,
                supportsDryRun: $skill->supportsDryRun,
                argumentPolicy: $skill->resolvedArgumentPolicy,
                inputs: $inputs,
                channels: $skill->resolvedChannels,
                executionKind: $skill->resolvedExecutionKind,
                skillClass: $className,
                icon: $skill->icon,
                entry: $skill->entry,
                hints: SkillEntry::fromRisk($skill->resolvedRiskLevel),
            );
        } catch (\Throwable $e) {
            // A skill that can't be built is dropped from the manifest — whether
            // from bad metadata (a ValueError) or a missing/miswired constructor
            // dependency (a TypeError/container error). Never drop it silently:
            // a vanished skill otherwise surfaces only as "the assistant can't do
            // X" with no signal. Log it so the misconfiguration is diagnosable.
            //
            // It WAS silent. The optional logger above is never supplied: all
            // five construction sites in this codebase build the registry with
            // no logger, and the class is not container-managed, so the comment
            // above described a promise nothing kept. StaticLoggerBridge is how
            // the rest of the framework surfaces exactly this — a record skipped
            // during a scan — and it needs nothing from the caller.
            $context = [
                'class' => $className,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ];

            if ($this->logger !== null) {
                $this->logger->warning('Failed to build skill manifest entry', $context);
            } else {
                StaticLoggerBridge::warning('llm', 'Failed to build skill manifest entry', $context);
            }

            return null;
        }
    }

    /**
     * An #[AsTool] as the planner's manifest entry. Core reads the tool, so the
     * manifest and an MCP client see the same name, schema and hints; the risk
     * level is derived from the hints for the screens that show it.
     *
     * @param ReflectionClass<object> $ref
     */
    private function toolEntry(ReflectionClass $ref, AsTool $tool): ?SkillEntry
    {
        if (!$tool->resolvedAllowed) {
            return null;
        }
        $definition = (new ToolRegistry())->define($ref, $tool);
        if ($definition->command === null && !$ref->implementsInterface(ToolInterface::class)) {
            throw new \ValueError('A tool that is not a console command must implement ' . ToolInterface::class . '.');
        }

        return new SkillEntry(
            name: $definition->name,
            sourceCommand: $definition->command,
            summary: $definition->summary,
            useWhen: $definition->useWhen,
            avoidWhen: $definition->avoidWhen,
            riskLevel: SkillEntry::riskOf($definition->destructive, $definition->idempotent),
            confirmation: AiConfirmationMode::from($definition->confirmation->value),
            supportsDryRun: $definition->supportsDryRun,
            argumentPolicy: AiArgumentPolicy::from($definition->argumentPolicy->value),
            inputs: self::inputsOf($definition),
            channels: $definition->surfaces,
            executionKind: AiExecutionKind::DirectCommand,
            skillClass: $definition->command === null ? $definition->class : null,
            title: $definition->title,
            hints: [
                'readOnly' => $definition->readOnly,
                'destructive' => $definition->destructive,
                'idempotent' => $definition->idempotent,
                'openWorld' => $definition->openWorld,
            ],
        );
    }

    /**
     * The tool's JSON Schema as the manifest's inputs: a boolean is a flag,
     * as a console switch is.
     *
     * @return array<string, array{type: string, required: bool, description: string}>
     */
    private static function inputsOf(ToolDefinition $tool): array
    {
        $properties = $tool->inputSchema['properties'] ?? [];
        $properties = $properties instanceof \stdClass ? get_object_vars($properties) : (is_array($properties) ? $properties : []);
        $required = $tool->inputSchema['required'] ?? [];
        $required = is_array($required) ? $required : [];
        $inputs = [];
        foreach ($properties as $name => $property) {
            $property = is_array($property) ? $property : [];
            $type = $property['type'] ?? 'string';
            $description = $property['description'] ?? '';
            $inputs[(string) $name] = [
                'type' => match ($type) {
                    'boolean' => 'flag',
                    'array' => 'array',
                    default => 'string',
                },
                'required' => in_array($name, $required, true),
                'description' => is_string($description) ? $description : '',
            ];
        }

        return $inputs;
    }

    /**
     * @return array<string, array{type: string, required: bool, description: string}>
     */
    private function buildInputs(ReflectionClass $ref, AsAiSkill $skill): array
    {
        if ($skill->resolvedArgumentPolicy === AiArgumentPolicy::None) {
            return [];
        }

        if ($skill->exposeArguments === [] && $skill->resolvedArgumentPolicy !== AiArgumentPolicy::All) {
            return [];
        }

        $optionMetadata = $this->tryGetOptionMetadata($ref);

        $argsToExpose = $skill->resolvedArgumentPolicy === AiArgumentPolicy::All
            ? array_keys($optionMetadata)
            : $skill->exposeArguments;

        $inputs = [];
        foreach ($argsToExpose as $argName) {
            $required = in_array($argName, $skill->requiredArguments, true);
            // Console options carry their own type + description; invocable-skill
            // arguments have no option source, so a declared argumentHint (see
            // AsAiSkill) turns them into a described string input instead of a
            // bare "flag" the model has to guess at.
            $meta = $optionMetadata[$argName]
                ?? (isset($skill->argumentHints[$argName])
                    ? ['type' => 'string', 'description' => $skill->argumentHints[$argName]]
                    : ['type' => 'flag', 'description' => '']);

            $inputs[$argName] = [
                'type' => $meta['type'],
                'required' => $required,
                'description' => ($meta['description'] === '' && isset($skill->argumentHints[$argName]))
                    ? $skill->argumentHints[$argName]
                    : $meta['description'],
            ];
        }

        return $inputs;
    }

    /**
     * @return array<string, array{description: string, type: string}>
     */
    private function tryGetOptionMetadata(ReflectionClass $ref): array
    {
        try {
            if (!$ref->isSubclassOf(Command::class)) {
                return [];
            }

            $ctor = $ref->getConstructor();
            if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                return [];
            }

            /** @var Command $command */
            $command = $ref->newInstance();

            $metadata = [];
            foreach ($command->getDefinition()->getOptions() as $option) {
                $type = match (true) {
                    $option->isArray() => 'array',
                    $option->acceptValue() => 'string',
                    default => 'flag',
                };
                $metadata[$option->getName()] = [
                    'description' => $option->getDescription(),
                    'type' => $type,
                ];
            }
            return $metadata;
        } catch (\Throwable) {
            // Command instantiation may fail — return empty metadata
            return [];
        }
    }

    private function classDiscovery(): ClassDiscovery
    {
        return $this->classDiscovery ??= new ClassDiscovery();
    }
}
