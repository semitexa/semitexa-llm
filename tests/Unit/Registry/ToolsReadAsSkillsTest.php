<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Registry;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;
use Semitexa\Llm\Application\Service\SkillExecutor;
use Semitexa\Llm\Application\Service\SkillRegistry;
use Semitexa\Llm\Attribute\AsAiSkill;
use Semitexa\Llm\Domain\Enum\AiConfirmationMode;
use Semitexa\Llm\Domain\Enum\AiRiskLevel;
use Semitexa\Llm\Domain\Model\SkillEntry;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;

/**
 * #[AsTool] (core) reads into the planner's manifest as #[AsAiSkill] did: a
 * skill moved to the new attribute keeps its entry, risk level included.
 */
final class ToolsReadAsSkillsTest extends TestCase
{
    #[Test]
    public function a_command_moved_to_as_tool_keeps_its_manifest_entry(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureNewCommand::class, ToolsFixtureOldCommand::class]);
        $entries = [];
        foreach ($manifest->skills as $entry) {
            $row = $entry->toArray();
            unset($row['name'], $row['source_command']);
            $entries[$entry->name] = $row;
        }

        self::assertSame(['tools-fixture:new', 'tools-fixture:old'], array_keys($entries));
        self::assertSame($entries['tools-fixture:old'], $entries['tools-fixture:new']);
        self::assertSame('medium', $entries['tools-fixture:new']['risk_level']);
        $inputs = $entries['tools-fixture:new']['inputs'];
        self::assertIsArray($inputs);
        self::assertSame(['flag', 'string'], array_column($inputs, 'type'));
    }

    #[Test]
    public function a_tool_carries_its_title_and_hints_and_an_old_skill_gets_them_from_its_risk(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureNewCommand::class, ToolsFixtureOldCommand::class]);
        $new = $manifest->skills[0];
        $old = $manifest->skills[1];

        self::assertSame('Fixture clear', $new->title);
        self::assertSame(['readOnly' => false, 'destructive' => true, 'idempotent' => true, 'openWorld' => false], $new->hints);
        self::assertNull($old->title);
        self::assertSame(['readOnly' => false, 'destructive' => true, 'idempotent' => true, 'openWorld' => true], $old->hints);
    }

    #[Test]
    public function one_name_is_one_entry_and_an_abstract_tool_is_left_out(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([
            ToolsFixtureNoteTwin::class,
            ToolsFixtureNote::class,
            ToolsFixtureAbstract::class,
            ToolsFixtureLegacyNote::class,
        ]);

        self::assertSame(['tools-fixture-note'], array_map(static fn (SkillEntry $e): string => $e->name, $manifest->skills));
        self::assertSame(ToolsFixtureNote::class, $manifest->skills[0]->skillClass, 'the first by class name, whatever the order found');
    }

    #[Test]
    public function a_declared_integer_keeps_its_type(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureCounter::class]);

        self::assertSame(['type' => 'integer', 'required' => true, 'description' => 'How many'], $manifest->skills[0]->inputs['count'] ?? null);
    }

    #[Test]
    public function a_tool_with_an_object_input_stays_off_the_assistant(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureFiltered::class, ToolsFixtureCounter::class]);

        self::assertSame(['tools-fixture-counter'], array_map(static fn (SkillEntry $e): string => $e->name, $manifest->skills));
    }

    #[Test]
    public function both_attributes_are_discovered_once_each(): void
    {
        $discovery = new class extends \Semitexa\Core\Discovery\ClassDiscovery {
            public function __construct()
            {
            }

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return match ($attributeClass) {
                    AsTool::class => [ToolsFixtureNote::class, ToolsFixtureNewCommand::class],
                    AsAiSkill::class => [ToolsFixtureOldCommand::class, ToolsFixtureNote::class],
                    default => [],
                };
            }
        };

        self::assertSame(
            [ToolsFixtureNote::class, ToolsFixtureNewCommand::class, ToolsFixtureOldCommand::class],
            SkillRegistry::skillClasses($discovery),
        );
    }

    #[Test]
    public function the_risk_level_round_trips_through_the_hints(): void
    {
        foreach (AiRiskLevel::cases() as $risk) {
            $hints = SkillEntry::fromRisk($risk);
            self::assertSame($risk, SkillEntry::riskOf($hints['destructive'], $hints['idempotent']), $risk->value);
        }
    }

    #[Test]
    public function a_tool_interface_class_runs_with_the_surface_it_was_called_on(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureNote::class]);
        self::assertSame(ToolsFixtureNote::class, $manifest->skills[0]->skillClass);
        self::assertSame(AiConfirmationMode::Never, $manifest->skills[0]->confirmation);
        self::assertSame('low', $manifest->skills[0]->riskLevel->value, 'additive: not destructive');

        $executor = new SkillExecutor(new Application());
        $result = $executor->execute('tools-fixture-note', ['text' => 'milk'], $manifest->forChannels(['web']), 'web');

        self::assertSame(0, $result->exitCode);
        self::assertSame('noted milk on web', $result->output);

        $failed = $executor->execute('tools-fixture-note', ['text' => ''], $manifest->forChannels(['web']), 'web');
        self::assertSame(1, $failed->exitCode);
        self::assertSame('Nothing to note.', $failed->error);
    }
}

#[AsCommand(name: 'tools-fixture:new', description: 'Clear the fixture.')]
#[AsTool(
    title: 'Fixture clear',
    useWhen: 'Asked to clear.',
    destructive: true,
    idempotent: true,
    openWorld: false,
    confirmation: ToolConfirmation::Always,
    exposeArguments: ['json', 'scope'],
    requiredArguments: ['scope'],
)]
final class ToolsFixtureNewCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('tools-fixture:new')
            ->addOption('json', null, InputOption::VALUE_NONE, 'As JSON')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED, 'What to clear');
    }
}

#[AsCommand(name: 'tools-fixture:old', description: 'Clear the fixture.')]
#[AsAiSkill(
    useWhen: 'Asked to clear.',
    riskLevel: AiRiskLevel::Medium,
    confirmation: AiConfirmationMode::Always,
    exposeArguments: ['json', 'scope'],
    requiredArguments: ['scope'],
)]
final class ToolsFixtureOldCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('tools-fixture:old')
            ->addOption('json', null, InputOption::VALUE_NONE, 'As JSON')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED, 'What to clear');
    }
}

#[AsTool(
    name: 'tools-fixture-note',
    summary: 'Note something.',
    destructive: false,
    confirmation: 'never',
    exposeArguments: ['text'],
    argumentHints: ['text' => 'What to note.'],
    surfaces: ['web'],
)]
final class ToolsFixtureNote implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        $text = $arguments['text'] ?? '';
        if (!is_string($text) || $text === '') {
            return ToolResult::error('Nothing to note.');
        }

        return ToolResult::text("noted {$text} on {$call->surface}");
    }
}

/** Takes ToolsFixtureNote's name: left out, with a warning. */
#[AsTool(name: 'tools-fixture-note', surfaces: ['web'])]
final class ToolsFixtureNoteTwin implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('twin');
    }
}

#[AsTool(name: 'tools-fixture-abstract', surfaces: ['web'])]
abstract class ToolsFixtureAbstract implements ToolInterface
{
}

/** An old skill under a tool's name: the tool keeps it. */
#[AsAiSkill(name: 'tools-fixture-note', channels: ['web'])]
final class ToolsFixtureLegacyNote implements \Semitexa\Llm\Domain\Contract\InvocableSkillInterface
{
    public function invoke(array $arguments): string
    {
        return 'legacy';
    }
}

#[AsTool(
    name: 'tools-fixture-counter',
    readOnly: true,
    requiredArguments: ['count'],
    inputSchema: ['properties' => ['count' => ['type' => 'integer', 'description' => 'How many']]],
    surfaces: ['web'],
)]
final class ToolsFixtureCounter implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

#[AsTool(
    name: 'tools-fixture-filtered',
    readOnly: true,
    inputSchema: ['properties' => ['filters' => ['type' => 'object', 'properties' => ['tag' => ['type' => 'string']]]]],
    surfaces: ['web'],
)]
final class ToolsFixtureFiltered implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}
