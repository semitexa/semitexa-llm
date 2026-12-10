<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Registry;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;
use Semitexa\Llm\Application\Service\SkillExecutor;
use Semitexa\Llm\Application\Service\SkillRegistry;
use Semitexa\Llm\Attribute\AsAiSkill;
use Semitexa\Llm\Domain\Contract\InvocableSkillInterface;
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
            // verify:accept-test-change title and hints are new in toArray() and differ by design (a tool's own hints, an old skill's from its risk); the next test asserts both
            unset($row['name'], $row['source_command'], $row['title'], $row['hints']);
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
    public function an_app_is_a_ui_entry_that_runs_nothing(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureApp::class, ToolsFixtureAppOff::class, ToolsFixtureToolAndApp::class]);

        self::assertSame(['ToolsFixtureApp'], array_map(static fn (SkillEntry $e): string => $e->name, $manifest->skills), 'an app switched off, and a class that is a tool and an app, are left out');
        $app = $manifest->skills[0];
        self::assertTrue($app->isUi());
        self::assertSame(['ui'], $app->channels);
        self::assertSame('sticky-note', $app->icon);
        self::assertSame('/fixture/app', $app->entry);
        self::assertSame('Fixture app', $app->title);
        self::assertSame(ToolsFixtureApp::class, $app->skillClass);
        self::assertSame(AiConfirmationMode::Never, $app->confirmation);
        self::assertSame([], $app->inputs);
        self::assertSame(['readOnly' => true, 'destructive' => false, 'idempotent' => true, 'openWorld' => false], $app->hints);
        self::assertSame('Fixture app', $app->toArray()['title']);
        self::assertSame($app->hints, $app->toArray()['hints']);
    }

    #[Test]
    public function an_old_skill_still_works_when_core_refuses_its_new_attribute(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureHalfMoved::class]);

        self::assertSame(['tools-fixture-half'], array_map(static fn (SkillEntry $e): string => $e->name, $manifest->skills));
        self::assertTrue($manifest->skills[0]->isUi(), 'the #[AsAiSkill] entry, since #[AsTool] refuses ui');
    }

    #[Test]
    public function a_tool_or_app_switched_off_is_not_brought_back_by_its_old_attribute(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureToolOff::class, ToolsFixtureAppOffWithLegacy::class, ToolsFixtureBrokenToolAppOff::class, ToolsFixtureCounter::class]);

        self::assertSame(['tools-fixture-counter'], array_map(static fn (SkillEntry $e): string => $e->name, $manifest->skills));
    }

    #[Test]
    public function an_apps_launch_arguments_reach_the_planner_as_an_old_ui_skills_did(): void
    {
        $manifest = (new SkillRegistry())->buildManifestFromClasses([ToolsFixtureAppWithArguments::class, ToolsFixtureLegacyUiWithArguments::class]);
        $byName = [];
        foreach ($manifest->skills as $entry) {
            $byName[$entry->name] = $entry->toArray();
        }

        $new = $byName['ToolsFixtureAppWithArguments'];
        $old = $byName['ToolsFixtureLegacyUiWithArguments'];
        self::assertSame($old['inputs'], $new['inputs']);
        self::assertSame($old['argument_policy'], $new['argument_policy']);
        self::assertSame('allowlisted', $new['argument_policy']);
        self::assertSame(['name', 'ref'], array_keys($new['inputs']));
        self::assertSame('Exact ref.', $new['inputs']['ref']['description']);
    }

    #[Test]
    public function a_class_that_does_not_load_is_left_out_without_throwing(): void
    {
        /** @var list<class-string> $classes */
        $classes = ['Semitexa\\Llm\\Tests\\Unit\\Registry\\NoSuchToolClass', ToolsFixtureCounter::class];

        self::assertSame(['tools-fixture-counter'], array_map(static fn (SkillEntry $e): string => $e->name, (new SkillRegistry())->buildManifestFromClasses($classes)->skills));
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
                    AsApp::class => [ToolsFixtureApp::class],
                    AsAiSkill::class => [ToolsFixtureOldCommand::class, ToolsFixtureNote::class],
                    default => [],
                };
            }
        };

        self::assertSame(
            [ToolsFixtureNote::class, ToolsFixtureNewCommand::class, ToolsFixtureApp::class, ToolsFixtureOldCommand::class],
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

#[AsApp(name: 'ToolsFixtureApp', title: 'Fixture app', entry: '/fixture/app', icon: 'sticky-note', summary: 'Open the fixture.')]
final class ToolsFixtureApp
{
}

#[AsApp(name: 'ToolsFixtureAppOff', title: 'Off', entry: '/fixture/off', allowed: false)]
final class ToolsFixtureAppOff
{
}

#[AsTool(name: 'tools-fixture-tool-and-app', surfaces: ['web'])]
#[AsApp(name: 'ToolsFixtureToolAndApp', title: 'Both', entry: '/fixture/both')]
final class ToolsFixtureToolAndApp implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

/** Moved halfway: core refuses the 'ui' surface, the old attribute still opens it. */
#[AsTool(name: 'tools-fixture-half', surfaces: ['ui'])]
#[AsAiSkill(name: 'tools-fixture-half', channels: ['ui'], confirmation: AiConfirmationMode::Never)]
final class ToolsFixtureHalfMoved
{
}

#[AsTool(name: 'tools-fixture-tool-off', surfaces: ['web'], allowed: false)]
#[AsAiSkill(name: 'tools-fixture-tool-off', channels: ['web'])]
final class ToolsFixtureToolOff implements ToolInterface, InvocableSkillInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }

    // A legacy path that works on its own, so only the switch keeps it out.
    public function invoke(array $arguments): string
    {
        return '';
    }
}

#[AsTool(name: 'ToolsFixtureBrokenToolAppOff', surfaces: ['ui'])]
#[AsApp(name: 'ToolsFixtureBrokenToolAppOff', title: 'Off', entry: '/fixture/broken-off', allowed: false)]
#[AsAiSkill(name: 'ToolsFixtureBrokenToolAppOff', channels: ['ui'], confirmation: AiConfirmationMode::Never)]
final class ToolsFixtureBrokenToolAppOff
{
}

#[AsApp(name: 'ToolsFixtureAppOffWithLegacy', title: 'Off', entry: '/fixture/off-legacy', allowed: false)]
#[AsAiSkill(name: 'ToolsFixtureAppOffWithLegacy', channels: ['ui'], confirmation: AiConfirmationMode::Never)]
final class ToolsFixtureAppOffWithLegacy
{
}

#[AsApp(name: 'ToolsFixtureAppWithArguments', title: 'Args', entry: '/fixture/args', exposeArguments: ['name', 'ref'], argumentHints: ['name' => 'The page as named.', 'ref' => 'Exact ref.'])]
final class ToolsFixtureAppWithArguments
{
}

#[AsAiSkill(name: 'ToolsFixtureLegacyUiWithArguments', channels: ['ui'], confirmation: AiConfirmationMode::Never, riskLevel: AiRiskLevel::Low, argumentPolicy: 'allowlisted', exposeArguments: ['name', 'ref'], argumentHints: ['name' => 'The page as named.', 'ref' => 'Exact ref.'], entry: '/fixture/legacy-args')]
final class ToolsFixtureLegacyUiWithArguments
{
}
