<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Connection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Llm\Application\Service\AnthropicProvider;
use Semitexa\Llm\Application\Service\Failover\FailoverProvider;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Application\Service\LocalOllamaProvider;
use Semitexa\Llm\Application\Service\OpenAiCompatibleProvider;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Application\Service\ScriptedProvider;
use Semitexa\Llm\Domain\Contract\LlmConnectionSourceInterface;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\LlmRouteOverrideInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmConnectionRefusal;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmRequest;

/** Whose key answers: the site's own connection, else the platform's, else .env's. */
final class StoredConnectionsTest extends TestCase
{
    private const ENV = ['LLM_BACKEND', 'LLM_DECIDER_MODEL', 'LLM_DECIDER_MODEL_ANTHROPIC', 'LLM_DECIDER_MODEL_GEMINI', 'LLM_FALLBACK', 'LLM_ROUTE_CHAT', 'LLM_ROUTE_SEO'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    private FakeHttpClient $http;

    /** @var list<array{string, array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $key) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key);
        }
        putenv('LLM_BACKEND=local');
        $this->http = new FakeHttpClient();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    #[Test]
    public function a_stored_connection_comes_before_the_settings(): void
    {
        $resolver = $this->resolver($this->gemini('c1'), $this->claude('c2'));

        self::assertSame(['gemini c1/', LlmBackend::Gemini, true], [self::said($resolver->provider()), $resolver->backend(), $resolver->supportsTools()]);
        self::assertSame(['gemini c1/', 'gemini c1/'], [self::said($resolver->route('chat')), self::said($resolver->fromMembers([]))], 'a route nobody configured, and no members, are the one in use');
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function without_one_the_settings_answer_as_before(bool $source): void
    {
        $resolver = $source ? $this->resolver() : $this->resolver(null);

        self::assertSame(['ollama', LlmBackend::Local, false], [self::said($resolver->provider()), $resolver->backend(), $resolver->supportsTools()]);
        self::assertSame(['anthropic', 'ollama'], [self::said($resolver->provider(LlmBackend::Anthropic)), self::said($resolver->route('chat'))]);
    }

    /** No worker is started anew for a new key: the source is asked at each use. */
    #[Test]
    public function a_change_is_in_use_at_the_next_call(): void
    {
        $source = new class($this->gemini('c1', key: 'made-up-key-one')) implements LlmConnectionSourceInterface {
            public function __construct(public ?LlmConnection $connection) {}

            public function connections(): array
            {
                return $this->connection === null ? [] : [$this->connection];
            }
        };
        $resolver = $this->resolver(null);
        self::set($resolver, 'connections', $source);
        $this->http->when('POST', '#^https://c1\.test/#', HttpResponse::make(200, '{"candidates":[{"content":{"parts":[{"text":"hi"}]}}]}'));

        $resolver->provider()->complete(new LlmRequest('', 'hi'));
        $source->connection = $this->gemini('c1', key: 'made-up-key-two');
        $resolver->provider()->complete(new LlmRequest('', 'hi'));
        $source->connection = null;

        self::assertSame(['made-up-key-one', 'made-up-key-two'], array_map(static fn (HttpRequest $r): ?string => $r->header('x-goog-api-key'), $this->http->recorded()));
        self::assertSame('ollama', self::said($resolver->provider()));
    }

    #[Test]
    public function a_backend_asked_for_by_name_is_its_connection_or_the_settings_one(): void
    {
        $resolver = $this->resolver($this->gemini('c1'), $this->claude('c2'), $this->claude('c3'));

        self::assertSame(['gemini c1/', 'anthropic c2/', 'remote ollama', 'ollama'], [
            self::said($resolver->provider(LlmBackend::Gemini)),
            self::said($resolver->provider(LlmBackend::Anthropic)),
            $resolver->provider(LlmBackend::RemoteOllama) instanceof RemoteOllamaProvider ? 'remote ollama' : '',
            self::said($resolver->provider(LlmBackend::Local)),
        ]);
        self::assertSame([true, false], [$resolver->supportsTools(LlmBackend::Anthropic), $resolver->supportsTools(LlmBackend::Local)]);
    }

    /** The settings name its reserves and routes for the platform's connection as they did for the settings' provider. */
    #[Test]
    public function the_platform_s_connection_has_the_reserves_and_routes_of_the_settings(): void
    {
        putenv('LLM_FALLBACK=anthropic');
        $resolver = $this->resolver($this->gemini('c1'));

        self::assertSame([['gemini', 'anthropic'], ['gemini c1/', 'anthropic']], [$resolver->routeSpecs('chat'), self::members($resolver->route('chat'))]);

        putenv('LLM_ROUTE_CHAT=anthropic,gemini:model-of-c1,local');
        self::assertSame(['anthropic', 'gemini c1/', 'ollama'], self::members($resolver->route('chat')));
    }

    /**
     * The rule of the whole feature: a site with a connection of its own is never moved to somebody else's key,
     * whatever the settings and the caller name.
     */
    #[Test]
    public function a_site_s_own_connection_serves_alone(): void
    {
        putenv('LLM_FALLBACK=anthropic');
        putenv('LLM_ROUTE_CHAT=anthropic,local');
        $resolver = $this->resolver($this->gemini('own', owner: 'site'));

        foreach ([
            'the one in use' => $resolver->provider(),
            'another one by name' => $resolver->provider(LlmBackend::Anthropic),
            'the local one by name' => $resolver->provider(LlmBackend::Local),
            'a route' => $resolver->route('chat'),
            'a route nobody configured' => $resolver->route('posts'),
            'the members of a turn' => $resolver->fromMembers(['anthropic', 'local']),
            'the decider' => $resolver->deciderProvider(),
            'the decider of another' => $resolver->deciderProvider(LlmBackend::Anthropic),
            'the decider of a route' => $resolver->deciderRoute('chat'),
        ] as $what => $provider) {
            self::assertSame('gemini own/@site', self::said($provider), $what);
        }
        self::assertTrue($resolver->routeSupportsTools('chat'), 'its own takes them, whatever the route names');
    }

    #[Test]
    public function a_site_whose_key_is_refused_is_told_so(): void
    {
        putenv('LLM_FALLBACK=anthropic');
        $resolver = $this->resolver($this->gemini('own', owner: 'site'));
        $this->http->when('POST', '#^https://own\.test/#', HttpResponse::make(401, '{"error":{"message":"no"}}'));

        $reply = $resolver->route('chat')->complete(new LlmRequest('', 'hi'));

        self::assertSame([false, LlmFailure::Unauthorized, 'HTTP 401: {"error":{"message":"no"}}'], [$reply->success, $reply->failure, $reply->error]);
        $this->http->assertSentCount(1);
    }

    /** With two of its own a site is still among its own: the kind asked for, else the first. */
    #[Test]
    public function a_site_with_two_has_the_one_asked_for(): void
    {
        $resolver = $this->resolver($this->gemini('own', owner: 'site'), $this->claude('own2', owner: 'site'));

        self::assertSame(['anthropic own2/@site', 'gemini own/@site'], [self::said($resolver->provider(LlmBackend::Anthropic)), self::said($resolver->provider(LlmBackend::RemoteOllama))]);

        // The routes of the settings are the platform's: a site's are served by the one it has in use.
        putenv('LLM_ROUTE_CHAT=anthropic,local');
        self::assertSame(['gemini own/@site', true], [self::said($resolver->route('chat')), $resolver->routeSupportsTools('chat')]);

        // And so it is asked whether it takes tools, not the one a route names: this one would drop them without a word.
        putenv('LLM_ROUTE_CHAT=anthropic');
        $ollama = new LlmConnection('own3', 'remote_ollama', 'Ours', ['m'], 'https://own3.test', owner: 'site');
        $resolver = $this->resolver($ollama, $this->claude('own2', owner: 'site'));
        self::assertSame(['remote_ollama own3/@site', false], [self::said($resolver->route('chat')), $resolver->routeSupportsTools('chat')]);
    }

    /** The decider model of the settings names a model the connection may not have: then the connection's own decides. */
    #[Test]
    public function a_decider_is_one_of_the_connection_s_models(): void
    {
        putenv('LLM_DECIDER_MODEL_GEMINI=small');
        self::assertSame('small', $this->resolver($this->gemini('c1', ['large', 'small']))->deciderProvider()->model());
        self::assertSame('large', $this->resolver($this->gemini('c1', ['large']))->deciderProvider()->model());
        self::assertSame('large', $this->resolver($this->gemini('c1', ['large']))->deciderRoute('chat')->model());
        $own = $this->resolver($this->gemini('own', ['large', 'small'], 'site'));
        self::assertSame(['small', 'large'], [$own->deciderRoute('chat')->model(), $own->route('chat')->model()], 'and of a site\'s own the same');

        // Whatever kind is asked for by name: the setting is that of the one which serves.
        self::assertSame(['small', 'gemini own/@site'], [$own->deciderProvider(LlmBackend::Anthropic)->model(), self::said($own->deciderProvider(LlmBackend::Anthropic))]);
        putenv('LLM_DECIDER_MODEL_ANTHROPIC=small');
        putenv('LLM_DECIDER_MODEL_GEMINI');
        self::assertSame('large', $own->deciderProvider(LlmBackend::Anthropic)->model());
        putenv('LLM_DECIDER_MODEL_ANTHROPIC');

        // The plain one is of LLM_BACKEND's provider alone, as before.
        putenv('LLM_DECIDER_MODEL=small');
        self::assertSame('large', $this->resolver($this->gemini('c1', ['large', 'small']))->deciderProvider()->model());
        putenv('LLM_BACKEND=gemini');
        self::assertSame('small', $this->resolver($this->gemini('c1', ['large', 'small']))->deciderProvider()->model());
    }

    /** One connection, one key, and for a task a model of its own: a cheap one for one, a strong one for another. */
    #[Test]
    #[TestWith([null])]
    #[TestWith(['site'])]
    public function a_route_with_a_model_of_its_own_is_served_by_it_and_the_rest_by_the_first(?string $owner): void
    {
        $resolver = $this->resolver($this->gemini('c1', ['large', 'small'], $owner, routes: ['chat' => 'small']));

        self::assertSame(['small', 'large', 'large'], [$resolver->route('chat')->model(), $resolver->route('seo')->model(), $resolver->provider()->model()]);
        self::assertSame(self::said($resolver->provider()), self::said($resolver->route('chat')), 'through the same connection, with its key');
        // A turn reads the route once and builds what it asks from that.
        self::assertSame([['gemini:small'], ['gemini']], [$resolver->routeSpecs('chat'), $resolver->routeSpecs('seo')]);
        self::assertSame(['small', 'large'], [$resolver->fromMembers($resolver->routeSpecs('chat'))->model(), $resolver->fromMembers($resolver->routeSpecs('seo'))->model()]);
        self::assertSame(['small', 'large'], [$resolver->deciderRoute('chat')->model(), $resolver->deciderRoute('seo')->model()]);
        self::assertSame([true, true], [$resolver->routeSupportsTools('chat'), $resolver->routeSupportsTools('seo')]);

        putenv('LLM_DECIDER_MODEL_GEMINI=large');
        self::assertSame('large', $resolver->deciderRoute('chat')->model(), 'a decider named by the settings goes before it, as before a model a route names');
    }

    /** It was chosen while the application runs, so it goes before the .env; what .env says of the other routes still counts. */
    #[Test]
    public function a_model_chosen_for_a_route_goes_before_the_settings_and_keeps_their_reserves(): void
    {
        putenv('LLM_FALLBACK=anthropic');
        putenv('LLM_ROUTE_CHAT=local');
        putenv('LLM_ROUTE_SEO=local');
        $resolver = $this->resolver($this->gemini('c1', ['large', 'small'], routes: ['chat' => 'small']));

        self::assertSame([['gemini:small', 'anthropic'], ['local']], [$resolver->routeSpecs('chat'), $resolver->routeSpecs('seo')]);
        self::assertSame([['gemini c1/', 'anthropic'], 'small', 'ollama'], [self::members($resolver->route('chat')), $resolver->route('chat')->model(), self::said($resolver->route('seo'))]);
    }

    /** The one place where an application itself decides comes first, as before every setting. */
    #[Test]
    public function the_application_s_own_word_on_a_route_goes_before_the_chosen_model(): void
    {
        $resolver = $this->resolver($this->gemini('c1', ['large', 'small'], routes: ['chat' => 'small', 'seo' => 'small']));
        self::set($resolver, 'routeOverride', new class implements LlmRouteOverrideInterface {
            public function members(string $route): ?array
            {
                return $route === 'chat' ? ['anthropic'] : null;
            }
        });

        self::assertSame(['anthropic', 'gemini c1/', 'small'], [self::said($resolver->route('chat')), self::said($resolver->route('seo')), $resolver->route('seo')->model()]);
    }

    /** What the platform's .env and code say of a route may name a model the site has too: it is not theirs to say. */
    #[Test]
    public function the_platform_s_settings_choose_no_model_for_a_site_s_own_connection(): void
    {
        putenv('LLM_ROUTE_CHAT=gemini:small');
        $resolver = $this->resolver($this->gemini('own', ['large', 'small'], 'site'));
        self::set($resolver, 'routeOverride', new class implements LlmRouteOverrideInterface {
            public function members(string $route): ?array
            {
                return $route === 'seo' ? ['gemini:small'] : null;
            }
        });

        self::assertSame([['gemini'], ['gemini']], [$resolver->routeSpecs('chat'), $resolver->routeSpecs('seo')]);
        self::assertSame(['large', 'large', 'large'], [$resolver->route('chat')->model(), $resolver->route('seo')->model(), $resolver->deciderRoute('chat')->model()]);
        self::assertSame('large', $resolver->fromMembers(['anthropic:small', 'gemini:small'])->model(), 'made for another provider, whose model may bear the same name');
        self::assertSame('large', $resolver->fromMembers(['gemini:gone'])->model(), 'one it does not have');
    }

    /** Its provider was in a package that is gone: there is nobody to ask, and no member to name. */
    #[Test]
    public function a_connection_of_a_kind_nobody_has_gives_a_route_no_member(): void
    {
        $resolver = $this->resolver(new LlmConnection('c1', 'gone', 'Theirs', ['large', 'small'], routes: ['chat' => 'small']));

        self::assertSame([[], []], [$resolver->routeSpecs('chat'), $resolver->routeSpecs('seo')]);
        self::assertSame(LlmFailure::Unconfigured, $resolver->route('chat')->complete(new LlmRequest('', 'hi'))->failure);
        $this->http->assertSentCount(0);
    }

    #[Test]
    public function an_ollama_server_behind_a_connection_is_asked_for_each_of_its_models(): void
    {
        $resolver = $this->resolver(new LlmConnection('c1', 'remote_ollama', 'Ours', ['large:8b', 'small:1b'], 'https://c1.test', routes: ['chat' => 'small:1b']));
        $this->http->when('POST', '#^https://c1\.test/#', HttpResponse::make(200, '{"message":{"content":"hi"},"done":true}'));

        foreach (['chat', 'seo'] as $route) {
            $resolver->route($route)->complete(new LlmRequest('', 'hi'));
        }

        self::assertSame(['small:1b', 'large:8b'], array_map(static fn (HttpRequest $r): mixed => is_array($body = json_decode((string) $r->body, true)) ? $body['model'] ?? null : null, $this->http->recorded()));

        $provider = (new RemoteOllamaProvider())->withConnection(new LlmConnection('c1', 'remote_ollama', 'Ours', ['large:8b', 'small:1b'], 'https://c1.test'));
        self::assertSame(['small:1b', 'large:8b', 'large:8b'], [$provider->withModel('small:1b')->model(), $provider->withModel('gone')->model(), $provider->model()], 'on a clone, and only on a model it has');

        // Without a connection it stays on its setting's model, whatever a decider of another provider's days is called.
        putenv('LLM_BACKEND=remote_ollama');
        putenv('LLM_DECIDER_MODEL=gemini-small');
        self::assertSame('model-of-settings', $this->resolver()->deciderProvider()->model());
    }

    /** A service that asks for no key would answer all the same, and nobody would learn that the one given for it is not used. */
    #[Test]
    public function a_connection_whose_key_cannot_be_used_asks_nobody(): void
    {
        $connection = new LlmConnection('c1', 'openai_compatible', 'Ours', ['one'], 'https://c1.test', keyIsUnusable: true);
        $resolver = $this->resolver($connection);
        $service = new OpenAiCompatibleProvider();
        foreach (['http' => $this->http, 'timeout' => 9, 'maxRetries' => 0, 'connectTimeout' => 2] as $property => $value) {
            self::set($service, $property, $value);
        }
        self::set($resolver, 'providers', LlmProviderRegistry::of(['openai_compatible' => $service]));

        foreach ([$resolver->provider(), $resolver->provider('openai_compatible'), $resolver->route('chat'), $resolver->deciderRoute('chat')] as $provider) {
            $reply = $provider->complete(new LlmRequest('', 'hi'));
            self::assertSame([false, false, 'The connection "Ours" has a key that cannot be used.', LlmFailure::Unconfigured], [$provider->healthCheck(), $reply->success, $reply->error, $reply->failure]);
        }
        self::assertEquals(new LlmConnectionRefusal('one', LlmFailure::Unconfigured), $resolver->check($connection));
        $this->http->assertSentCount(0);
    }

    /** Whose key would answer nobody can say then, so none does. */
    #[Test]
    public function connections_that_cannot_be_read_are_no_empty_list(): void
    {
        putenv('LLM_FALLBACK=anthropic');
        $resolver = $this->resolver(null);
        self::set($resolver, 'connections', new class implements LlmConnectionSourceInterface {
            public function connections(): array
            {
                throw new \RuntimeException('the database is away');
            }
        });

        foreach ([$resolver->provider(), $resolver->provider(LlmBackend::Anthropic), $resolver->route('chat'), $resolver->deciderRoute('chat')] as $provider) {
            $reply = $provider->complete(new LlmRequest('', 'hi'));
            self::assertSame([false, false, 'The connections to model providers cannot be read.', LlmFailure::Unconfigured], [$provider->healthCheck(), $reply->success, $reply->error, $reply->failure]);
        }
        $this->http->assertSentCount(0);
        self::assertSame(['llm.connections_unreadable', ['error' => 'RuntimeException: the database is away']], $this->logged[0]);
    }

    /**
     * Read a second time in one call, the source could say "none" after it had failed, and .env's key would answer.
     *
     * @param \Closure(LlmProviderResolver): (LlmProviderInterface|bool) $call
     */
    #[Test]
    #[DataProvider('calls')]
    public function one_call_looks_at_the_connections_once(\Closure $call): void
    {
        $source = new class implements LlmConnectionSourceInterface {
            public int $read = 0;

            public function connections(): array
            {
                return ++$this->read === 1 ? throw new \RuntimeException('the database is away') : [];
            }
        };
        $resolver = $this->resolver(null);
        self::set($resolver, 'connections', $source);
        $said = static function () use ($call, $resolver, $source): array {
            $answer = $call($resolver);

            return [$source->read, $answer instanceof LlmProviderInterface ? $answer->name() : $answer];
        };

        // The one that stands for connections nobody could read takes tools, and refuses the call. The settings' does not take any.
        $tools = is_bool($call($this->resolver()));
        self::assertSame([1, $tools ? true : 'unavailable'], $said());
        self::assertSame([2, $tools ? false : 'ollama'], $said(), 'the next call looks again');
    }

    /** @return iterable<string, array{\Closure(LlmProviderResolver): (LlmProviderInterface|bool)}> */
    public static function calls(): iterable
    {
        yield 'the one in use' => [static fn (LlmProviderResolver $r): LlmProviderInterface => $r->provider()];
        yield 'one by name' => [static fn (LlmProviderResolver $r): LlmProviderInterface => $r->provider(LlmBackend::Local)];
        yield 'the decider' => [static fn (LlmProviderResolver $r): LlmProviderInterface => $r->deciderProvider()];
        yield 'a route' => [static fn (LlmProviderResolver $r): LlmProviderInterface => $r->route('chat')];
        yield 'the decider of a route' => [static fn (LlmProviderResolver $r): LlmProviderInterface => $r->deciderRoute('chat')];
        yield 'the members of a turn' => [static fn (LlmProviderResolver $r): LlmProviderInterface => $r->fromMembers(['local'])];
        yield 'their deciders' => [static fn (LlmProviderResolver $r): LlmProviderInterface => $r->fromMembers(['local'], true)];
        yield 'whether it takes tools' => [static fn (LlmProviderResolver $r): bool => $r->supportsTools()];
        yield 'whether a route takes tools' => [static fn (LlmProviderResolver $r): bool => $r->routeSupportsTools('chat')];
        yield 'whether the members of a turn take tools' => [static fn (LlmProviderResolver $r): bool => $r->membersSupportTools(['local'])];
    }

    /** A package that brought the kind is gone: nobody else answers instead of it. */
    #[Test]
    public function a_connection_of_an_unknown_kind_says_so(): void
    {
        putenv('LLM_FALLBACK=anthropic');
        $resolver = $this->resolver(new LlmConnection('c1', 'mistral', 'Main', ['m']));

        foreach ([$resolver->provider(), $resolver->route('chat'), $resolver->deciderProvider()] as $provider) {
            self::assertSame('The connection "Main" cannot be used. No installed package has a model provider "mistral".', $provider->complete(new LlmRequest('', 'hi'))->error);
        }
        self::assertSame('anthropic', self::said($resolver->provider(LlmBackend::Anthropic)), 'the platform may still name another');
        self::assertEquals(new LlmConnectionRefusal('m', LlmFailure::Unconfigured), $resolver->check(new LlmConnection('c1', 'mistral', 'Main', ['m'])));
    }

    #[Test]
    public function a_test_s_own_provider_wins_over_a_stored_connection(): void
    {
        $scripted = new ScriptedProvider(['hi']);
        $resolver = $this->resolver($this->gemini('own', owner: 'site'))->withProvider($scripted);

        self::assertSame([$scripted, $scripted, $scripted], [$resolver->provider(), $resolver->route('chat'), $resolver->deciderProvider()]);
    }

    /** Before a key is kept: is it taken, and is each model there. */
    #[Test]
    public function a_connection_is_tried_with_each_of_its_models(): void
    {
        $resolver = $this->resolver();
        $this->http->when('GET', '#/models/(one|two)$#', HttpResponse::make(200, '{"name":"models/one"}'));
        $this->http->when('GET', '#/models/gone$#', HttpResponse::make(404, '{}'));

        self::assertNull($resolver->check($this->gemini('new', ['one', 'two'])));
        self::assertEquals(new LlmConnectionRefusal('gone', LlmFailure::Unconfigured), $resolver->check($this->gemini('new', ['one', 'gone', 'two'])));
        self::assertSame(
            ['one', 'two', 'one', 'gone'],
            array_map(static fn (HttpRequest $r): string => substr($r->url, (int) strrpos($r->url, '/') + 1), $this->http->recorded()),
            'the first refusal is enough',
        );
    }

    #[Test]
    public function the_kinds_a_connection_can_be_made_to_are_known_by_name(): void
    {
        $types = $this->resolver()->types();

        self::assertSame(
            [['anthropic', true, true], ['gemini', true, true], ['remote_ollama', false, false]],
            array_map(static fn (LlmProviderType $t): array => [$t->name, $t->needsKey, $t->address !== ''], $types),
        );
        foreach ($types as $type) {
            self::assertInstanceOf(LlmBackend::class, LlmBackend::tryFrom($type->name), $type->name);
        }
    }

    /**
     * @param non-empty-list<string> $models
     * @param array<string, string> $routes
     */
    private function gemini(string $id, array $models = ['model-of-c1'], ?string $owner = null, string $key = 'made-up-key', array $routes = []): LlmConnection
    {
        return new LlmConnection($id, 'gemini', 'Main', $models, 'https://' . $id . '.test', $key, $owner, routes: $routes);
    }

    private function claude(string $id, ?string $owner = null): LlmConnection
    {
        return new LlmConnection($id, 'anthropic', 'Second', ['claude'], 'https://' . $id . '.test', 'made-up-key', $owner);
    }

    /** As the container makes it, with a source that gives these connections; without a source for null. */
    private function resolver(?LlmConnection ...$connections): LlmProviderResolver
    {
        $resolver = new LlmProviderResolver();
        $providers = ['local' => new LocalOllamaProvider(), 'remote_ollama' => new RemoteOllamaProvider(), 'gemini' => new GeminiProvider(), 'anthropic' => new AnthropicProvider()];
        foreach ($providers as $name => $provider) {
            foreach (['http' => $this->http, 'baseUrl' => 'https://' . $name . '.settings.test', 'model' => 'model-of-settings', 'timeout' => 9, 'maxRetries' => 0, 'connectTimeout' => 2] as $property => $value) {
                self::set($provider, $property, $value);
            }
            if (property_exists($provider, 'apiKey')) {
                self::set($provider, 'apiKey', 'key-of-the-settings');
            }
            if ($provider instanceof GeminiProvider) {
                self::set($provider, 'contextCache', false);
            }
        }
        self::set($resolver, 'providers', LlmProviderRegistry::of($providers));
        $logged = &$this->logged;
        self::set($resolver, 'logger', new class($logged) implements LoggerInterface {
            /** @param list<array{string, array<string, mixed>}> $logged */
            public function __construct(private array &$logged) {}

            public function error(string $message, array $context = []): void { $this->logged[] = [$message, $context]; }
            public function critical(string $message, array $context = []): void {}
            public function warning(string $message, array $context = []): void {}
            public function info(string $message, array $context = []): void {}
            public function notice(string $message, array $context = []): void {}
            public function debug(string $message, array $context = []): void {}
        });
        $stored = array_values(array_filter($connections));
        if ($connections === [] || $stored !== []) {
            self::set($resolver, 'connections', new class($stored) implements LlmConnectionSourceInterface {
                /** @param list<LlmConnection> $stored */
                public function __construct(private readonly array $stored) {}

                public function connections(): array
                {
                    return $this->stored;
                }
            });
        }

        return $resolver;
    }

    /** Which provider, and through which connection. */
    private static function said(LlmProviderInterface $provider): string
    {
        return trim($provider->name() . ' ' . ($provider instanceof SupportsConnectionsInterface ? $provider->connectionMark() : ''));
    }

    /** @return list<string> */
    private static function members(LlmProviderInterface $route): array
    {
        self::assertInstanceOf(FailoverProvider::class, $route);

        return array_map(self::said(...), $route->providers());
    }

    private static function set(object $target, string $property, mixed $value): void
    {
        (new \ReflectionProperty($target, $property))->setValue($target, $value);
    }
}
