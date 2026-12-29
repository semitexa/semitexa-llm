<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Connection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Llm\Application\Service\AnthropicProvider;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Application\Service\LocalOllamaProvider;
use Semitexa\Llm\Application\Service\OpenAiCompatibleProvider;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Application\Service\ScriptedProvider;
use Semitexa\Llm\Domain\Contract\LlmConnectionSourceInterface;
use Semitexa\Llm\Domain\Contract\LlmRouteOverrideInterface;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmSettingsProvider;
use Semitexa\Llm\Tests\Fixtures\Provider\AcmeProvider;

/** What the settings name, and whether it is asked: told to whoever looks at the stored connections and finds none. */
final class ProvidersOfSettingsTest extends TestCase
{
    private const KEY = 'made-up-key-of-the-settings';

    private const NAMES = ['LLM_BACKEND', 'LLM_BASE_URL', 'LLM_MODEL', 'LLM_FALLBACK', 'LLM_ROUTE_CHAT', 'LLM_ROUTE_SEO', 'LLM_DECIDER_MODEL',
        'LLM_DECIDER_MODEL_LOCAL', 'LLM_DECIDER_MODEL_ANTHROPIC', 'LLM_DECIDER_MODEL_GEMINI', 'LLM_DECIDER_MODEL_OPENAI_COMPATIBLE', 'LLM_DECIDER_MODEL_REMOTE_OLLAMA'];

    /** @var array<string, string|false> */
    private array $before = [];

    private FakeHttpClient $http;

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->before[$name] = getenv($name);
            putenv($name . '='); // set and empty: the .env file is not read underneath
        }
        $this->http = new FakeHttpClient();
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    /**
     * @param array<string, string> $env
     * @param list<LlmConnection> $stored
     * @param list<string> $expected
     * @param array<string, array<string, string>> $with what the settings give a provider otherwise than here
     */
    #[Test]
    #[DataProvider('settings')]
    public function each_provider_of_the_settings_is_told_of_and_whether_it_is_asked(array $env, array $stored, array $expected, array $with = []): void
    {
        foreach ($env as $name => $value) {
            putenv("{$name}={$value}");
        }

        $told = $this->resolver($stored, $with)->ofSettings(['chat', 'seo']);

        self::assertSame($expected, array_map(self::said(...), $told));
        self::assertSame([], $this->http->recorded(), 'nobody is asked for it');
        // verify:accept-test-change where nobody is told of there is nothing to hold it, and the list above says so
        self::assertStringNotContainsString(self::KEY, print_r($told, true));
    }

    /** @return iterable<string, array{0: array<string, string>, 1: list<LlmConnection>, 2: list<string>, 3?: array<string, array<string, string>>}> */
    public static function settings(): iterable
    {
        $claude = ['LLM_BACKEND' => 'anthropic'];
        yield 'one, and nothing stored' => [$claude, [], ['in_use anthropic "Anthropic Claude" of-anthropic']];
        yield 'none, and an Ollama nobody spoke of' => [[], [], []];
        yield 'a name nobody has' => [['LLM_BACKEND' => 'claude'], [], []];
        yield 'an Ollama that is named' => [['LLM_BACKEND' => 'local'], [], ['in_use local "Ollama" of-local at https://local.settings.test']];
        yield 'an Ollama whose address is' => [['LLM_BASE_URL' => 'http://ollama:11434'], [], ['in_use local "Ollama" of-local at https://local.settings.test']];
        yield 'an Ollama whose model is' => [['LLM_MODEL' => 'gemma'], [], ['in_use local "Ollama" of-local at https://local.settings.test']];
        yield 'one with reserves' => [$claude + ['LLM_FALLBACK' => 'gemini,local'], [], [
            'in_use anthropic "Anthropic Claude" of-anthropic', 'reserve gemini "Google Gemini" of-gemini', 'reserve local "Ollama" of-local at https://local.settings.test',
        ]];
        $ollama = 'local "Ollama" of-local at https://local.settings.test';
        $gemini = 'gemini "Google Gemini" of-gemini';
        yield 'a reserve behind an Ollama nobody spoke of, which is asked first all the same' => [['LLM_FALLBACK' => 'gemini'], [], ["in_use {$ollama}", "reserve {$gemini}"]];
        yield 'one of a single task beside it' => [['LLM_ROUTE_SEO' => 'gemini'], [], ["in_use {$ollama}", "in_use {$gemini}"]];
        yield 'an Ollama that a task names' => [['LLM_ROUTE_CHAT' => ' Local '], [], ["in_use {$ollama}"]];
        yield 'an Ollama that a task names with a model, which only LLM_MODEL changes' => [['LLM_ROUTE_CHAT' => 'local:strong'], [], ["in_use {$ollama}"]];
        yield 'an Ollama that a task names first' => [['LLM_ROUTE_CHAT' => 'local,gemini'], [], ["in_use {$ollama}", "reserve {$gemini}"]];
        yield 'an Ollama that is a reserve by name' => [['LLM_FALLBACK' => 'local'], [], ["in_use {$ollama}"]];
        yield 'a name that only begins like it' => [['LLM_FALLBACK' => 'locally'], [], []];
        yield 'another one for a task' => [['LLM_BACKEND' => 'gemini', 'LLM_ROUTE_CHAT' => 'anthropic:strong,gemini:quick'], [], [
            'in_use gemini "Google Gemini" of-gemini, quick', 'in_use anthropic "Anthropic Claude" strong',
        ]];
        yield 'a reserve of the last task, in use for the rest' => [['LLM_BACKEND' => 'gemini', 'LLM_ROUTE_SEO' => 'anthropic,gemini'], [], [
            'in_use gemini "Google Gemini" of-gemini', 'in_use anthropic "Anthropic Claude" of-anthropic',
        ]];
        yield 'a cheaper model that picks the tool' => [$claude + ['LLM_DECIDER_MODEL' => 'cheap'], [], ['in_use anthropic "Anthropic Claude" of-anthropic, cheap']];
        yield 'one without its key' => [$claude, [], ['unused anthropic "Anthropic Claude" of-anthropic lacks ANTHROPIC_API_KEY'], ['anthropic' => ['apiKey' => '']]];
        yield 'the reserve of one without its key' => [$claude + ['LLM_FALLBACK' => 'gemini'], [], [
            'in_use gemini "Google Gemini" of-gemini', 'unused anthropic "Anthropic Claude" of-anthropic lacks ANTHROPIC_API_KEY',
        ], ['anthropic' => ['apiKey' => '']]];
        yield 'none with a key' => [['LLM_BACKEND' => 'gemini'], [], ['unused gemini "Google Gemini" of-gemini lacks GEMINI_API_KEY'], ['gemini' => ['apiKey' => '']]];
        yield 'a service without an address and a model' => [['LLM_BACKEND' => 'openai_compatible'], [], ['unused openai_compatible "OpenAI-compatible"  lacks OPENAI_COMPATIBLE_BASE_URL, OPENAI_COMPATIBLE_MODEL'],
            ['openai_compatible' => ['baseUrl' => ' ', 'model' => '', 'apiKey' => '']]];
        yield 'a service whose model the task names' => [['LLM_BACKEND' => 'openai_compatible', 'LLM_ROUTE_CHAT' => 'openai_compatible:own'], [], ['in_use openai_compatible "OpenAI-compatible" own at https://openai_compatible.settings.test'],
            ['openai_compatible' => ['model' => '']]];
        yield 'an Ollama server without an address' => [['LLM_BACKEND' => 'remote_ollama'], [], ['unused remote_ollama "Ollama" of-remote_ollama lacks LLM_REMOTE_OLLAMA_URL'], ['remote_ollama' => ['baseUrl' => '']]];
        yield 'an address with a password and a key in it' => [['LLM_BACKEND' => 'remote_ollama'], [], ['in_use remote_ollama "Ollama" of-remote_ollama at https://ai.example.com:8443/api/v1'],
            ['remote_ollama' => ['baseUrl' => 'https://us:' . self::KEY . '@ai.example.com:8443/api/v1/?key=' . self::KEY . '#' . self::KEY]]];
        yield 'an address that is none' => [['LLM_BACKEND' => 'remote_ollama'], [], ['in_use remote_ollama "Ollama" of-remote_ollama at …'], ['remote_ollama' => ['baseUrl' => 'us:' . self::KEY . '@ai']]];
        foreach ([
            'a key in its path' => ['https://ai.example.com/' . self::KEY . '/v1', 'https://ai.example.com/…'],
            'a path that ends as a plain one' => ['https://ai.example.com/of-ours/api', 'https://ai.example.com/…'],
            'a path that goes on after a plain one' => ["https://ai.example.com/v1\n" . self::KEY, 'https://ai.example.com/…'],
            'the paths that services have' => ['https://ai.example.com/compatible-mode/v1beta/openai', 'https://ai.example.com/compatible-mode/v1beta/openai'],
            'a slash in its password' => ['https://us:12/' . self::KEY . '@ai.example.com', '…'],
            'a question mark in its name' => ['https://' . self::KEY . '?x@ai.example.com', '…'],
            'a second at-sign' => ['https://us:x@' . self::KEY . '/x@ai.example.com', '…'],
            'no scheme' => ['ai.example.com:8080/v1', '…'],
            'a key for its scheme' => [self::KEY . 'https://ai.example.com/v1', '…'],
            'another scheme' => [self::KEY . '://ai.example.com/v1', '…'],
            'a query without its question mark' => ['https://ai.example.com&key=' . self::KEY, '…'],
            'a key behind a space' => ['https://ai.example.com ' . self::KEY, '…'],
            'an at-sign that is written in code' => ['https://us%3A' . self::KEY . '%40ai.example.com/v1', '…'],
            'an at-sign written in code behind a slash' => ['https://' . self::KEY . '/x%40ai.example.com/v1', '…'],
            'a question mark in its name, and the at-sign in code' => ['https://' . self::KEY . '?x%40ai.example.com', '…'],
            'an at-sign in its query' => ['https://' . self::KEY . '/?to=us@ai.example.com', '…'],
            'a port that is none' => ['https://ai.example.com:' . self::KEY, '…'],
            'a number for its host, in capitals' => ['HTTP://[2001:DB8::1]:11434/v1/', 'HTTP://[2001:DB8::1]:11434/v1'],
            'a name without a dot' => ['http://my_ollama-1:11434', 'http://my_ollama-1:11434'],
            'a query alone' => ['https://ai.example.com?key=' . self::KEY, 'https://ai.example.com'],
        ] as $case => [$address, $said]) {
            yield "an address with {$case}" => [['LLM_BACKEND' => 'openai_compatible'], [], ["in_use openai_compatible \"OpenAI-compatible\" of-openai_compatible at {$said}"], ['openai_compatible' => ['baseUrl' => $address]]];
        }
        foreach ([
            'anthropic' => ['Anthropic Claude', ['apiKey' => 'ANTHROPIC_API_KEY', 'baseUrl' => 'ANTHROPIC_BASE_URL', 'model' => 'ANTHROPIC_MODEL']],
            'gemini' => ['Google Gemini', ['apiKey' => 'GEMINI_API_KEY', 'baseUrl' => 'GEMINI_BASE_URL', 'model' => 'GEMINI_MODEL']],
            'remote_ollama' => ['Ollama', ['baseUrl' => 'LLM_REMOTE_OLLAMA_URL', 'model' => 'LLM_REMOTE_OLLAMA_MODEL']],
            'local' => ['Ollama', ['baseUrl' => 'LLM_BASE_URL', 'model' => 'LLM_MODEL']],
        ] as $name => [$title, $settings]) {
            yield "{$name}, everything of which is empty" => [['LLM_BACKEND' => $name], [], ["unused {$name} \"{$title}\"  lacks " . implode(', ', $settings)], [$name => array_map(static fn (): string => ' ', $settings)]];
        }
        yield 'one that lacks the model only to answer, and picks the tool' => [['LLM_BACKEND' => 'openai_compatible', 'LLM_DECIDER_MODEL' => 'cheap', 'LLM_FALLBACK' => 'gemini'], [], [
            'in_use openai_compatible "OpenAI-compatible" cheap at https://openai_compatible.settings.test lacks OPENAI_COMPATIBLE_MODEL', 'in_use gemini "Google Gemini" of-gemini',
        ], ['openai_compatible' => ['model' => '']]];

        $gemini = new LlmConnection('c1', 'gemini', 'Main', ['one'], key: 'made-up-key');
        yield 'a stored one in place of an Ollama nobody spoke of' => [['LLM_FALLBACK' => 'anthropic'], [$gemini], ['reserve anthropic "Anthropic Claude" of-anthropic']];
        yield 'a stored one in place of an Ollama that is named' => [['LLM_BACKEND' => 'local'], [$gemini], ["unused {$ollama}"]];
        yield 'a stored one of the kind whose key the settings lack' => [['LLM_BACKEND' => 'gemini', 'LLM_FALLBACK' => 'anthropic'], [$gemini], ['reserve anthropic "Anthropic Claude" of-anthropic', 'unused gemini "Google Gemini" of-gemini lacks GEMINI_API_KEY'], ['gemini' => ['apiKey' => '']]];
        yield 'a stored one whose key cannot be used' => [['LLM_FALLBACK' => 'anthropic'], [new LlmConnection('c1', 'gemini', 'Main', ['one'], keyIsUnusable: true)], ['in_use anthropic "Anthropic Claude" of-anthropic']];
        yield 'a stored one, and one that another kept for a task with a model of its own' => [$claude + ['LLM_ROUTE_SEO' => 'anthropic:cheap'], [$gemini], ['in_use anthropic "Anthropic Claude" cheap']];
        yield 'a stored one, and an Ollama that a task names' => [['LLM_ROUTE_SEO' => 'local'], [$gemini], ["in_use {$ollama}"]];
        yield 'a stored one answers instead' => [$claude, [$gemini], ['unused anthropic "Anthropic Claude" of-anthropic']];
        yield 'a stored one of the same kind does' => [['LLM_BACKEND' => 'gemini'], [$gemini], ['unused gemini "Google Gemini" of-gemini']];
        yield 'a stored one, and the reserves of the settings' => [$claude + ['LLM_FALLBACK' => 'anthropic'], [$gemini], ['reserve anthropic "Anthropic Claude" of-anthropic']];
        yield 'a stored one, and a task of the settings' => [['LLM_BACKEND' => 'gemini', 'LLM_ROUTE_SEO' => 'anthropic:cheap,gemini'], [$gemini], ['in_use anthropic "Anthropic Claude" cheap', 'unused gemini "Google Gemini" of-gemini']];
        yield 'a site\'s own, which has no reserves' => [$claude + ['LLM_FALLBACK' => 'anthropic'], [new LlmConnection('c1', 'gemini', 'Main', ['one'], key: 'made-up-key', owner: 'shop')], ['unused anthropic "Anthropic Claude" of-anthropic']];
    }

    /** While the stored ones cannot be read, nobody is asked by the settings either. */
    #[Test]
    public function connections_that_cannot_be_read_leave_the_settings_unused(): void
    {
        putenv('LLM_BACKEND=anthropic');
        $resolver = $this->resolver([]);
        self::set($resolver, 'connections', new class() implements LlmConnectionSourceInterface {
            public function connections(): array
            {
                throw new \RuntimeException('The database is away.');
            }
        });

        self::assertSame(['unused anthropic "Anthropic Claude" of-anthropic'], array_map(self::said(...), $resolver->ofSettings(['chat'])));
    }

    /** What the application itself names for a task is asked by the settings as well. */
    #[Test]
    public function a_provider_that_the_application_names_is_one_of_them(): void
    {
        putenv('LLM_BACKEND=anthropic');
        $resolver = $this->resolver([]);
        self::set($resolver, 'routeOverride', new class() implements LlmRouteOverrideInterface {
            public function members(string $route): ?array
            {
                return $route === 'chat' ? ['gemini:chosen'] : null;
            }
        });

        self::assertSame(['in_use anthropic "Anthropic Claude" of-anthropic', 'in_use gemini "Google Gemini" chosen'], array_map(self::said(...), $resolver->ofSettings(['chat'])));
        self::assertSame(['in_use anthropic "Anthropic Claude" of-anthropic'], array_map(self::said(...), $resolver->ofSettings()), 'of a task that nobody asked about nothing is said');
    }

    /** No setting names the Ollama then, and with a stored connection in use it is not asked by default either. */
    #[Test]
    public function an_ollama_that_the_administrator_chose_beside_a_stored_connection_is_told_of(): void
    {
        $resolver = $this->resolver([new LlmConnection('c1', 'gemini', 'Main', ['one'], key: 'made-up-key')]);
        self::set($resolver, 'routeOverride', new class() implements LlmRouteOverrideInterface {
            public function members(string $route): ?array
            {
                return $route === 'chat' ? ['local'] : null;
            }
        });

        self::assertSame(['in_use local "Ollama" of-local at https://local.settings.test'], array_map(self::said(...), $resolver->ofSettings(['chat', 'seo'])));
    }

    /** The log and system:doctor say why nobody can ask it; whoever answers instead is in use. */
    #[Test]
    public function a_provider_that_two_classes_claim_is_not_told_of(): void
    {
        putenv('LLM_BACKEND=acme');
        putenv('LLM_FALLBACK=gemini');
        $resolver = $this->resolver([]);
        $registry = (new \ReflectionProperty($resolver, 'providers'))->getValue($resolver);
        self::assertInstanceOf(LlmProviderRegistry::class, $registry);
        self::set($registry, 'broken', ['acme' => 'More than one class is the model provider "acme".']);

        self::assertSame(['in_use gemini "Google Gemini" of-gemini'], array_map(self::said(...), $resolver->ofSettings(['chat'])));
    }

    /** One that says nothing of its settings is taken at its name. */
    #[Test]
    public function a_provider_of_another_package_is_told_of_too(): void
    {
        putenv('LLM_BACKEND=acme');
        $resolver = new LlmProviderResolver();
        self::set($resolver, 'providers', LlmProviderRegistry::of(['acme' => new ScriptedProvider([])]));

        $told = $resolver->ofSettings(['chat']);

        self::assertSame(['acme', 'in_use', []], [$told[0]->name, $told[0]->standing->value, $told[0]->missing]);
    }

    /** Its public address is no secret, whatever words it is of; with a path of one's own it may be. */
    #[Test]
    public function the_public_address_of_a_provider_of_another_package_is_known_by_all_of_it(): void
    {
        putenv('LLM_BACKEND=acme');
        $acme = new AcmeProvider();
        self::set($acme, 'model', 'medium');
        $resolver = new LlmProviderResolver();
        self::set($resolver, 'providers', LlmProviderRegistry::of(['acme' => $acme]));

        self::set($acme, 'baseUrl', AcmeProvider::type()->address);
        self::assertSame(['in_use acme "Acme AI" medium'], array_map(self::said(...), $resolver->ofSettings()));
        self::set($acme, 'baseUrl', AcmeProvider::type()->address . '/' . self::KEY);
        self::assertSame(['in_use acme "Acme AI" medium at https://api.acme.test/…'], array_map(self::said(...), $resolver->ofSettings()));
    }

    private static function said(LlmSettingsProvider $one): string
    {
        return "{$one->standing->value} {$one->name} \"{$one->title}\" " . implode(', ', $one->models)
            . ($one->address === '' ? '' : ' at ' . $one->address) . ($one->missing === [] ? '' : ' lacks ' . implode(', ', $one->missing));
    }

    /**
     * @param list<LlmConnection> $stored
     * @param array<string, array<string, string>> $with
     */
    private function resolver(array $stored, array $with = []): LlmProviderResolver
    {
        $providers = ['local' => new LocalOllamaProvider(), 'remote_ollama' => new RemoteOllamaProvider(), 'gemini' => new GeminiProvider(), 'anthropic' => new AnthropicProvider(), 'openai_compatible' => new OpenAiCompatibleProvider()];
        foreach ($providers as $name => $provider) {
            $address = $provider instanceof GeminiProvider || $provider instanceof AnthropicProvider ? $provider::type()->address : "https://{$name}.settings.test";
            $of = ($with[$name] ?? []) + ['http' => $this->http, 'baseUrl' => $address, 'model' => 'of-' . $name] + (property_exists($provider, 'apiKey') ? ['apiKey' => self::KEY] : []);
            foreach ($of as $property => $value) {
                self::set($provider, $property, $value);
            }
        }
        $resolver = new LlmProviderResolver();
        self::set($resolver, 'providers', LlmProviderRegistry::of($providers));
        self::set($resolver, 'connections', new class($stored) implements LlmConnectionSourceInterface {
            /** @param list<LlmConnection> $stored */
            public function __construct(private readonly array $stored) {}

            public function connections(): array
            {
                return $this->stored;
            }
        });

        return $resolver;
    }

    private static function set(object $target, string $property, mixed $value): void
    {
        (new \ReflectionProperty($target, $property))->setValue($target, $value);
    }
}
