<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\ImpliesService;
use Semitexa\Llm\Application\Service\Connection\UnavailableProvider;
use Semitexa\Llm\Application\Service\Connection\UsesConnection;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Attribute\AsLlmProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Llm\Tests\Fixtures\Provider\AcmeProvider;
use Semitexa\Llm\Tests\Fixtures\Provider\AnotherAcme;
use Semitexa\Llm\Tests\Fixtures\Provider\DeclaredProviders;
use Semitexa\Llm\Tests\Fixtures\Provider\NamedWithADash;
use Semitexa\Llm\Tests\Fixtures\Provider\PretendsToBeGemini;

/** The model providers by name, whichever package they come from. */
final class LlmProviderRegistryTest extends TestCase
{
    private string|false $setting;

    protected function setUp(): void
    {
        $this->setting = getenv('LLM_BACKEND');
        putenv('LLM_BACKEND='); // unset, the .env of the project would be read
    }

    protected function tearDown(): void
    {
        putenv($this->setting === false ? 'LLM_BACKEND' : 'LLM_BACKEND=' . $this->setting);
    }

    /** With the application's own discovery, as `system:doctor` makes it. */
    #[Test]
    public function the_providers_of_this_package_are_declared_under_the_names_they_had(): void
    {
        $registry = new LlmProviderRegistry();
        $had = array_column(LlmBackend::cases(), 'value');
        sort($had);
        $own = ['anthropic', 'gemini', 'local', 'openai_compatible', 'remote_ollama'];

        self::assertSame(['anthropic', 'gemini', 'local', 'remote_ollama'], $had);
        self::assertSame($own, array_values(array_intersect($registry->names(), $own)));
        self::assertSame([], $registry->faults());
    }

    #[Test]
    public function a_provider_of_another_package_is_found_by_its_attribute(): void
    {
        $acme = new AcmeProvider();
        $declared = new DeclaredProviders([GeminiProvider::class => new GeminiProvider(), AcmeProvider::class => $acme]);
        $registry = $declared->registry;

        self::assertSame($acme, $registry->get('acme'));
        self::assertSame(['acme', 'gemini'], $registry->names());
        self::assertSame([[true, null], [false, 'No installed package has a model provider "mistral".']], [
            [$registry->isDeclared('acme'), $registry->problemOf('acme')],
            [$registry->isDeclared('mistral'), $registry->problemOf('mistral')],
        ]);
        self::assertSame(['Acme AI', 'Google Gemini'], array_map(static fn (LlmProviderType $type): string => $type->title, $registry->types()));
        self::assertSame([[], [], 1], [$registry->faults(), $declared->log->entries, $declared->looked], 'read once, for all of these questions');
    }

    /** Whoever chooses one reads the title, not the name. */
    #[Test]
    public function the_kinds_to_connect_to_stand_by_title(): void
    {
        $declared = new DeclaredProviders([AcmeProvider::class => new AcmeProvider(), TitledFirst::class => new TitledFirst(), GeminiProvider::class => new GeminiProvider()]);

        self::assertSame(['abacus', 'Acme AI', 'Google Gemini'], array_map(static fn (LlmProviderType $type): string => $type->title, $declared->registry->types()));
    }

    /** No #[AsService] beside it: core takes the carriers of an attribute that says so for services. */
    #[Test]
    public function the_attribute_alone_makes_a_class_a_service(): void
    {
        self::assertContains(ImpliesService::class, (array) class_implements(AsLlmProvider::class));
    }

    /** One that is reached by its settings alone is asked as any other, and no connection is made to it. */
    #[Test]
    public function a_provider_without_connections_is_no_kind_to_connect_to(): void
    {
        $declared = new DeclaredProviders([AnotherAcme::class => new AnotherAcme()]);
        $registry = $declared->registry;

        self::assertSame([['acme'], []], [$registry->names(), $registry->types()]);
        self::assertSame('from the other class', $registry->get('acme')->complete(new LlmRequest('', 'hi'))->content);
    }

    /** Were the later one to win, a package could be handed the key of a provider it is not. */
    #[Test]
    public function a_name_two_classes_claim_is_nobody_s(): void
    {
        $declared = new DeclaredProviders([PretendsToBeGemini::class => new PretendsToBeGemini(), GeminiProvider::class => new GeminiProvider(), AcmeProvider::class => new AcmeProvider()]);
        $registry = $declared->registry;
        $said = 'More than one class is the model provider "gemini", so none of them is asked: ' . GeminiProvider::class . ', ' . PretendsToBeGemini::class . '.';

        self::assertSame([$said, true, ['acme'], [$said]], [$registry->problemOf('gemini'), $registry->isDeclared('gemini'), $registry->names(), $registry->faults()]);
        self::assertSame([$said, LlmFailure::Unconfigured], $this->refusalOf($registry->get('gemini')));
        self::assertSame([['error', 'llm.providers_declared_wrongly', ['faults' => [$said]]]], $declared->log->entries);
    }

    /** @param class-string|string $class */
    #[Test]
    #[DataProvider('wrong')]
    public function a_wrong_declaration_is_said_and_leaves_the_others_alone(string $class, ?string $name, string $said): void
    {
        $declared = new DeclaredProviders([$class => new \stdClass(), AcmeProvider::class => new AcmeProvider()]);
        $registry = $declared->registry;

        self::assertSame([['acme'], [$said]], [$registry->names(), $registry->faults()]);
        self::assertSame('Acme AI', implode(', ', array_map(static fn (LlmProviderType $type): string => $type->title, $registry->types())));
        if ($name !== null) {
            self::assertSame($said, $registry->problemOf($name));
        }
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function wrong(): iterable
    {
        $letters = ') has a name that is not a lower-case letter followed by lower-case letters, digits and _, 32 in all at most.';
        yield 'a capital' => [NamedWithACapital::class, 'aCme', 'The model provider "aCme" (' . NamedWithACapital::class . $letters];
        yield 'a dash' => [NamedWithADash::class, 'acme-ai', 'The model provider "acme-ai" (' . NamedWithADash::class . $letters];
        yield 'an end of line' => [NamedOverTwoLines::class, "acme\n", "The model provider \"acme\n\" (" . NamedOverTwoLines::class . $letters];
        yield 'a letter too many' => [NamedTooLong::class, 'a23456789_123456789_123456789_123', 'The model provider "a23456789_123456789_123456789_123" (' . NamedTooLong::class . $letters];
        yield 'digits alone' => [NamedByANumber::class, '42', 'The model provider "42" (' . NamedByANumber::class . $letters];
        yield 'no such class' => ['Semitexa\Nowhere\Gone', null, 'Semitexa\Nowhere\Gone cannot be a model provider: it cannot be loaded.'];
        yield 'no provider' => [IsNoProvider::class, 'nobody', 'The model provider "nobody" (' . IsNoProvider::class . ') does not implement ' . LlmProviderInterface::class . '.'];
        yield 'another name in its type' => [SaysAnotherName::class, 'other', 'The model provider "other" (' . SaysAnotherName::class . ') does not give this name in its type(), so no connection would lead to it.'];
        yield 'a type that fails' => [HasNoType::class, 'typeless', 'The model provider "typeless" (' . HasNoType::class . ') does not give this name in its type(), so no connection would lead to it.'];
    }

    /** The longest name, and one of a single letter. */
    /** Such a class is in no list of the declared ones: not said here, it would just not be there. */
    #[Test]
    public function a_declared_class_that_does_not_load_is_said(): void
    {
        $file = static function (string $source): string {
            $path = (string) tempnam(sys_get_temp_dir(), 'provider');
            file_put_contents($path, $source);

            return $path;
        };
        $files = ['App\\Broken' => $file("<?php #[AsLlmProvider('broken')] final class Broken extends Gone {}"), 'App\\Other' => $file('<?php final class Other extends Gone {}'), 'App\\Small' => $file("<?php #[asllmprovider('small')] final class Small extends Gone {}")];
        $declared = new DeclaredProviders([AcmeProvider::class => new AcmeProvider()]);
        $declared->dropped = $files + ['App\\Removed' => '/no/such/file.php'];

        try {
            self::assertSame(
                ['App\\Broken cannot be a model provider: Class "Gone" not found', 'App\\Small cannot be a model provider: Class "Gone" not found', 'App\\Removed cannot be a model provider: Class "Gone" not found'],
                $declared->registry->faults(),
            );
            self::assertSame(['acme'], $declared->registry->names());
        } finally {
            array_map(unlink(...), $files);
        }
    }

    #[Test]
    public function a_name_may_be_as_long_as_what_keeps_it(): void
    {
        $declared = new DeclaredProviders([NamedAtLength::class => new NamedAtLength(), NamedShort::class => new NamedShort()]);
        $registry = $declared->registry;

        self::assertSame([['a', 'a23456789_123456789_123456789_12'], []], [$registry->names(), $registry->faults()]);
    }

    #[Test]
    public function one_that_cannot_be_built_fails_its_own_calls_and_the_log_says_why(): void
    {
        $declared = new DeclaredProviders([AcmeProvider::class => null, GeminiProvider::class => new \stdClass()]);
        $registry = $declared->registry;

        self::assertSame(['The model provider "acme" (' . AcmeProvider::class . ') could not be built; the log says why.', LlmFailure::Unconfigured], $this->refusalOf($registry->get('acme')));
        self::assertSame(['The model provider "gemini" (' . GeminiProvider::class . ') could not be built; the log says why.', LlmFailure::Unconfigured], $this->refusalOf($registry->get('gemini')));
        self::assertSame([
            ['error', 'llm.provider_not_built', ['provider' => 'acme', 'class' => AcmeProvider::class, 'error' => 'RuntimeException: ACME_URL is a list']],
            ['error', 'llm.provider_not_built', ['provider' => 'gemini', 'class' => GeminiProvider::class, 'error' => 'the container has something else for this class: stdClass']],
        ], $declared->log->entries);
    }

    /** @param list<array{string, string, array<string, mixed>}> $logged */
    #[Test]
    #[DataProvider('settings')]
    public function the_setting_names_one_of_them_and_the_local_one_when_it_names_nobody(string $setting, string $serves, array $logged): void
    {
        putenv('LLM_BACKEND=' . $setting);
        $declared = new DeclaredProviders([AcmeProvider::class => new AcmeProvider()]);
        $registry = $declared->registry;

        self::assertSame([$serves, $serves], [$registry->ofSettings(), $registry->ofSettings()]);
        self::assertSame($logged, $declared->log->entries);
    }

    /** @return iterable<string, array{string, string, list<array{string, string, array<string, mixed>}>}> */
    public static function settings(): iterable
    {
        yield 'empty' => ['', 'local', []];
        yield 'one of another package' => ['acme', 'acme', []];
        yield 'in another case' => ['Acme', 'local', [['warning', 'llm.unknown_backend', ['LLM_BACKEND' => 'Acme', 'used' => 'local']]]];
        yield 'nobody' => ['mistral', 'local', [['warning', 'llm.unknown_backend', ['LLM_BACKEND' => 'mistral', 'used' => 'local']]]];
    }

    /** Not the local one: the name is somebody's, and who is asked instead would be a surprise. */
    #[Test]
    public function a_setting_that_names_one_who_cannot_be_asked_stays(): void
    {
        putenv('LLM_BACKEND=acme');
        $declared = new DeclaredProviders([AcmeProvider::class => new AcmeProvider(), AnotherAcme::class => new AnotherAcme()]);
        $registry = $declared->registry;

        self::assertSame('acme', $registry->ofSettings());
        self::assertSame(['llm.providers_declared_wrongly'], array_column($declared->log->entries, 1));
    }

    /** @return array{?string, ?LlmFailure} */
    private function refusalOf(LlmProviderInterface $provider): array
    {
        self::assertInstanceOf(UnavailableProvider::class, $provider);
        $response = $provider->complete(new LlmRequest('', 'hi'));

        return [$response->error, $response->failure];
    }
}

trait Silent
{
    public function name(): string { return ''; }
    public function baseUrl(): string { return ''; }
    public function model(): string { return ''; }
    public function healthCheck(): bool { return true; }
    public function complete(LlmRequest $request): LlmResponse { return new LlmResponse('', true); }
}

#[AsLlmProvider('aCme')]
final class NamedWithACapital implements LlmProviderInterface { use Silent; }

#[AsLlmProvider('42')]
final class NamedByANumber implements LlmProviderInterface { use Silent; }

#[AsLlmProvider("acme\n")]
final class NamedOverTwoLines implements LlmProviderInterface { use Silent; }

#[AsLlmProvider('a23456789_123456789_123456789_123')]
final class NamedTooLong implements LlmProviderInterface { use Silent; }

#[AsLlmProvider('a23456789_123456789_123456789_12')]
final class NamedAtLength implements LlmProviderInterface { use Silent; }

#[AsLlmProvider('a')]
final class NamedShort implements LlmProviderInterface { use Silent; }

#[AsLlmProvider('nobody')]
final class IsNoProvider {}

#[AsLlmProvider('other')]
final class SaysAnotherName implements LlmProviderInterface, SupportsConnectionsInterface
{
    use Silent, UsesConnection { Silent::healthCheck insteadof UsesConnection; }

    protected string $baseUrl = '';
    protected string $model = '';

    public static function type(): LlmProviderType { return new LlmProviderType('acme', 'Acme AI', '', '', needsKey: false); }
    public function refusal(?string $model = null): ?LlmFailure { return null; }
}

#[AsLlmProvider('zeta')]
final class TitledFirst implements LlmProviderInterface, SupportsConnectionsInterface
{
    use Silent, UsesConnection { Silent::healthCheck insteadof UsesConnection; }

    protected string $baseUrl = '';
    protected string $model = '';

    public static function type(): LlmProviderType { return new LlmProviderType('zeta', 'abacus', '', '', needsKey: false); }
    public function refusal(?string $model = null): ?LlmFailure { return null; }
}

#[AsLlmProvider('typeless')]
final class HasNoType implements LlmProviderInterface, SupportsConnectionsInterface
{
    use Silent, UsesConnection { Silent::healthCheck insteadof UsesConnection; }

    protected string $baseUrl = '';
    protected string $model = '';

    public static function type(): LlmProviderType { throw new \LogicException('not yet'); }
    public function refusal(?string $model = null): ?LlmFailure { return null; }
}
