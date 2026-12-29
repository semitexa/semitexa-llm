<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Llm\Application\Service\Failover\FailoverProvider;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Application\Service\LocalOllamaProvider;
use Semitexa\Llm\Domain\Contract\LlmConnectionSourceInterface;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmConnectionRefusal;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Tests\Fixtures\CollectedLog;
use Semitexa\Llm\Tests\Fixtures\Provider\AcmeProvider;
use Semitexa\Llm\Tests\Fixtures\Provider\AnotherAcme;
use Semitexa\Llm\Tests\Fixtures\Provider\DeclaredProviders;
use Semitexa\Llm\Tests\Fixtures\Provider\NamedWithADash;

/** A model provider another package brings is asked in every way one of this package is. */
final class AddedProviderTest extends TestCase
{
    private const ENV = ['LLM_BACKEND', 'LLM_DECIDER_MODEL', 'LLM_DECIDER_MODEL_ACME', 'LLM_FALLBACK', 'LLM_ROUTE_CHAT', 'LLM_ROUTE_SEO'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /** @var array<string, true> */
    private array $savedWarned = [];

    private FakeHttpClient $http;

    private CollectedLog $log;

    protected function setUp(): void
    {
        foreach (self::ENV as $key) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key . '='); // unset, the .env of the project would be read
        }
        $this->http = new FakeHttpClient();
        $this->log = new CollectedLog();
        $warned = new \ReflectionProperty(LlmProviderResolver::class, 'warnedUnknown');
        /** @var array<string, true> $saved */
        $saved = $warned->getValue();
        $this->savedWarned = $saved;
        $warned->setValue(null, []);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        (new \ReflectionProperty(LlmProviderResolver::class, 'warnedUnknown'))->setValue(null, $this->savedWarned);
    }

    /** @param array<string, string> $settings */
    #[Test]
    #[DataProvider('ways')]
    public function it_is_asked_by_its_name(array $settings, \Closure $ask, string $model): void
    {
        foreach ($settings as $key => $value) {
            putenv($key . '=' . $value);
        }
        $provider = $ask($this->resolver());

        self::assertInstanceOf(AcmeProvider::class, $provider);
        self::assertSame($model, $provider->model());
        $this->http->queue(HttpResponse::make(200, 'hello'));
        self::assertSame('hello', $provider->complete(new LlmRequest('', 'hi'))->content);
        self::assertSame(['https://api.acme.test/llm/v2/answers', 'Bearer key-of-settings'], $this->asked());
        self::assertSame([], $this->log->entries);
    }

    /** @return iterable<string, array{array<string, string>, \Closure(LlmProviderResolver): LlmProviderInterface, string}> */
    public static function ways(): iterable
    {
        yield 'LLM_BACKEND' => [['LLM_BACKEND' => 'acme'], static fn (LlmProviderResolver $r) => $r->provider(), 'medium'];
        yield 'LLM_BACKEND, a route nobody configured' => [['LLM_BACKEND' => 'acme'], static fn (LlmProviderResolver $r) => $r->route('chat'), 'medium'];
        yield 'LLM_BACKEND, no members' => [['LLM_BACKEND' => 'acme'], static fn (LlmProviderResolver $r) => $r->fromMembers([]), 'medium'];
        yield 'by the code, beside another' => [['LLM_BACKEND' => 'gemini'], static fn (LlmProviderResolver $r) => $r->provider('acme'), 'medium'];
        yield 'a route, on a model of its own' => [['LLM_ROUTE_CHAT' => 'Acme:large'], static fn (LlmProviderResolver $r) => $r->route('chat'), 'large'];
        yield 'its decider model' => [['LLM_DECIDER_MODEL_ACME' => 'small', 'LLM_DECIDER_MODEL' => 'a-model-of-local'], static fn (LlmProviderResolver $r) => $r->deciderProvider('acme'), 'small'];
        yield 'the plain decider model, when LLM_BACKEND names it' => [['LLM_BACKEND' => 'acme', 'LLM_DECIDER_MODEL' => 'small'], static fn (LlmProviderResolver $r) => $r->deciderProvider(), 'small'];
        yield 'the decider model of a route' => [['LLM_ROUTE_CHAT' => 'acme:large', 'LLM_DECIDER_MODEL_ACME' => 'small'], static fn (LlmProviderResolver $r) => $r->deciderRoute('chat'), 'small'];
        yield 'the plain decider model is of LLM_BACKEND alone' => [['LLM_BACKEND' => 'gemini', 'LLM_DECIDER_MODEL' => 'a-model-of-gemini'], static fn (LlmProviderResolver $r) => $r->deciderProvider('acme'), 'medium'];
    }

    #[Test]
    public function it_stands_in_a_route_with_a_reserve_behind_it(): void
    {
        putenv('LLM_ROUTE_CHAT=acme:large,gemini');
        $resolver = $this->resolver();
        $route = $resolver->route('chat');

        self::assertSame(['acme:large', 'gemini'], $resolver->routeSpecs('chat'));
        self::assertInstanceOf(FailoverProvider::class, $route);
        self::assertSame([['acme', 'large'], ['gemini', 'model-of-gemini']], array_map(static fn (LlmProviderInterface $p): array => [$p->name(), $p->model()], $route->providers()));
        self::assertSame([true, true, false], [$resolver->routeSupportsTools('chat'), $resolver->supportsTools('acme'), $resolver->supportsTools(LlmBackend::Local)]);
    }

    /** The enum names those that come with the package, and only those. */
    #[Test]
    public function the_backend_in_use_is_none_of_the_enum_s(): void
    {
        putenv('LLM_BACKEND=acme');
        self::assertNull($this->resolver()->backend());

        putenv('LLM_BACKEND=gemini');
        self::assertSame([LlmBackend::Gemini, null], [$this->resolver()->backend(), $this->resolver($this->connection())->backend()]);
    }

    #[Test]
    public function it_is_a_kind_a_connection_can_be_made_to(): void
    {
        self::assertSame([['acme', 'Acme AI'], ['gemini', 'Google Gemini']], array_map(static fn (LlmProviderType $type): array => [$type->name, $type->title], $this->resolver()->types()));
    }

    #[Test]
    #[TestWith([null, 'the platform\'s'])]
    #[TestWith(['site', 'the site\'s'])]
    public function a_stored_connection_to_it_answers_with_its_own_address_and_key(?string $owner, string $whose): void
    {
        putenv('LLM_BACKEND=gemini');
        $resolver = $this->resolver($this->connection($owner));

        foreach ([$resolver->provider(), $resolver->route('chat'), $resolver->provider('acme')] as $provider) {
            $this->http->reset();
            $this->http->queue(HttpResponse::make(200, 'hello'));
            self::assertSame(['hello', 'large'], [$provider->complete(new LlmRequest('', 'hi'))->content, $provider->model()], $whose);
            self::assertSame(['https://acme.site.test/answers', 'Bearer made-up-key'], $this->asked(), $whose);
        }
    }

    /** Before the key is kept. */
    #[Test]
    public function a_connection_to_it_is_tried_at_its_address(): void
    {
        $this->http->queue(HttpResponse::make(200, '{"id":"large"}'));
        self::assertNull($this->resolver()->check($this->connection()));
        self::assertSame(['https://acme.site.test/models/large', 'Bearer made-up-key'], $this->asked());

        $this->http->queue(HttpResponse::make(401, '{"error":"no"}'));
        self::assertEquals(new LlmConnectionRefusal('large', LlmFailure::Unauthorized), $this->resolver()->check($this->connection()));
    }

    /** Two packages with one name: neither is asked, whichever way it is named, and nobody answers for them. */
    #[Test]
    public function a_name_two_packages_claim_says_so_and_nobody_answers_instead(): void
    {
        putenv('LLM_BACKEND=acme');
        $said = 'More than one class is the model provider "acme", so none of them is asked: ' . AcmeProvider::class . ', ' . AnotherAcme::class . '.';
        $declared = $this->declared([AnotherAcme::class => new AnotherAcme()]);
        $stored = 'The connection "Main" cannot be used. ' . $said;

        self::assertSame(
            [$said, $said, $said, $said, $stored, $stored],
            array_map(static fn (LlmProviderInterface $p): ?string => $p->complete(new LlmRequest('', 'hi'))->error, [
                $this->resolver(declared: $declared)->provider(),
                $this->resolver(declared: $declared)->provider('acme'),
                $this->resolver(declared: $declared)->route('chat'),
                $this->resolver(declared: $declared)->deciderProvider(),
                $this->resolver($this->connection(), declared: $declared)->provider(),
                $this->resolver($this->connection('site'), declared: $declared)->route('chat'),
            ]),
        );
        self::assertEquals(new LlmConnectionRefusal('large', LlmFailure::Unconfigured), $this->resolver(declared: $declared)->check($this->connection()));
        self::assertSame([], $this->http->recorded());
    }

    /** A reserve named in the settings is another matter: it was put there to answer when the first cannot. */
    #[Test]
    public function in_a_route_the_reserve_answers_for_a_name_two_packages_claim(): void
    {
        putenv('LLM_ROUTE_CHAT=acme:large,gemini');
        $this->http->queue(HttpResponse::make(200, '{"candidates":[{"content":{"parts":[{"text":"from the reserve"}]},"finishReason":"STOP"}]}'));

        $answer = $this->resolver(declared: $this->declared([AnotherAcme::class => new AnotherAcme()]))->route('chat')->complete(new LlmRequest('', 'hi'));

        self::assertSame('from the reserve', $answer->content);
        self::assertSame(['llm.failover', 'llm.failover.served'], array_column($this->log->entries, 1));
        self::assertSame(['unavailable:acme', 'unconfigured'], [$this->log->entries[0][2]['from'] ?? null, $this->log->entries[0][2]['failure'] ?? null], 'the log names who was asked for');
    }

    /** Each once in a worker, not with every call. */
    #[Test]
    public function what_a_route_names_in_vain_is_logged(): void
    {
        putenv('LLM_ROUTE_CHAT=mistral,gemini,local:big');
        putenv('LLM_ROUTE_SEO=gemini,Grok:4,mistral');
        $resolver = $this->resolver();
        foreach (['chat', 'seo', 'chat', 'seo'] as $route) {
            $resolver->route($route);
        }

        self::assertSame([
            ['warning', 'llm.route_unknown_backend', ['route' => 'chat', 'unknown' => ['mistral']]],
            ['warning', 'llm.route_model_ignored', ['backend' => 'local', 'asked' => 'big', 'used' => 'llama']],
            ['warning', 'llm.route_unknown_backend', ['route' => 'seo', 'unknown' => ['Grok', 'mistral']]],
        ], $this->log->entries);
    }

    /**
     * A typo in LLM_BACKEND leaves the local model, as it always has, and one letter in another case is a typo:
     * what stayed on this machine before must not start to leave it. Asked for by name, nobody answers.
     */
    #[Test]
    #[TestWith(['mistral'])]
    #[TestWith(['Gemini'])]
    #[TestWith([''])]
    public function a_name_nobody_has(string $name): void
    {
        putenv('LLM_BACKEND=' . $name);
        $resolver = $this->resolver();

        self::assertSame(['local', LlmBackend::Local], [$resolver->provider()->baseUrl(), $resolver->backend()]);
        self::assertSame('No installed package has a model provider "' . $name . '".', $resolver->provider($name)->complete(new LlmRequest('', 'hi'))->error);
        self::assertFalse($resolver->provider($name)->healthCheck());
    }

    /** Its class is there, so nobody is asked instead of it, whether the settings name it or a route does. */
    #[Test]
    public function one_whose_name_is_none_says_so(): void
    {
        putenv('LLM_BACKEND=acme-ai');
        putenv('LLM_ROUTE_CHAT=acme-ai:large');
        $declared = $this->declared([NamedWithADash::class => new NamedWithADash()]);
        $said = 'The model provider "acme-ai" (' . NamedWithADash::class . ') has a name that is not a lower-case letter followed by lower-case letters, digits and _, 32 in all at most.';

        foreach ([$this->resolver(declared: $declared)->provider(), $this->resolver(declared: $declared)->route('chat'), $this->resolver(declared: $declared)->route('seo')] as $provider) {
            self::assertSame($said, $provider->complete(new LlmRequest('', 'hi'))->error);
        }
    }

    /** A worker that is told to leave stops looking half way. Who is there then nobody knows, so nobody answers. */
    #[Test]
    public function while_the_classes_cannot_be_looked_for_each_call_says_so(): void
    {
        putenv('LLM_BACKEND=acme');
        putenv('LLM_ROUTE_CHAT=acme:large');
        $declared = $this->declared();
        $declared->fails = 'the worker is draining';
        $resolver = $this->resolver(declared: $declared);

        self::assertSame(
            array_fill(0, 4, 'The model providers could not be looked for: the worker is draining'),
            array_map(static fn (LlmProviderInterface $p): ?string => $p->complete(new LlmRequest('', 'hi'))->error, [
                $resolver->provider(),
                $resolver->provider(LlmBackend::Gemini),
                $resolver->route('chat'),
                $resolver->deciderProvider(),
            ]),
        );
        self::assertSame([[], ['The model providers could not be looked for: the worker is draining']], [$resolver->types(), $declared->registry->faults()]);
        // A turn reads its members once and is built from them later, when they may be found again: not `local` then.
        self::assertSame([['acme:large'], ['acme']], [$resolver->routeSpecs('chat'), $resolver->routeSpecs('seo')]);

        $declared->fails = null;
        self::assertSame(['acme', 'large', []], [$resolver->provider()->name(), $resolver->route('chat')->model(), $declared->registry->faults()], 'looked for again');
    }

    /** It is reached by its settings alone, so a connection to it was made by hand, or by an earlier version of it. */
    #[Test]
    public function a_connection_to_one_that_takes_none_says_so(): void
    {
        $declared = new DeclaredProviders([AnotherAcme::class => new AnotherAcme()]);

        self::assertSame(
            'The connection "Main" cannot be used. The model provider "acme" is reached by its settings alone.',
            $this->resolver($this->connection(), declared: $declared)->provider()->complete(new LlmRequest('', 'hi'))->error,
        );
    }

    private function connection(?string $owner = null): LlmConnection
    {
        return new LlmConnection('c1', 'acme', 'Main', ['large'], 'https://acme.site.test', 'made-up-key', $owner);
    }

    /** @param array<string, object> $more */
    private function declared(array $more = []): DeclaredProviders
    {
        $acme = new AcmeProvider();
        $gemini = new GeminiProvider();
        $local = new LocalOllamaProvider();
        foreach ([[$acme, ['baseUrl' => 'https://api.acme.test/llm/v2', 'model' => 'medium', 'apiKey' => 'key-of-settings']], [$gemini, ['baseUrl' => 'https://gemini.test', 'model' => 'model-of-gemini', 'apiKey' => 'key-of-gemini', 'timeout' => 9, 'connectTimeout' => 2, 'maxRetries' => 0, 'contextCache' => false]], [$local, ['baseUrl' => 'local', 'model' => 'llama']]] as [$provider, $values]) {
            foreach (['http' => $this->http] + $values as $property => $value) {
                (new \ReflectionProperty($provider, $property))->setValue($provider, $value);
            }
        }

        return new DeclaredProviders([AcmeProvider::class => $acme, GeminiProvider::class => $gemini, LocalOllamaProvider::class => $local] + $more);
    }

    private function resolver(?LlmConnection $stored = null, ?DeclaredProviders $declared = null): LlmProviderResolver
    {
        $resolver = new LlmProviderResolver();
        $parts = ['providers' => ($declared ?? $this->declared())->registry, 'logger' => $this->log];
        if ($stored !== null) {
            $parts['connections'] = new class($stored) implements LlmConnectionSourceInterface {
                public function __construct(private readonly LlmConnection $stored) {}

                public function connections(): array
                {
                    return [$this->stored];
                }
            };
        }
        foreach ($parts as $property => $part) {
            (new \ReflectionProperty($resolver, $property))->setValue($resolver, $part);
        }

        return $resolver;
    }

    /** @return array{string, ?string} where the only request went, and with which key */
    private function asked(): array
    {
        $requests = $this->http->recorded();
        self::assertCount(1, $requests);
        $request = $requests[0];
        self::assertInstanceOf(HttpRequest::class, $request);

        return [$request->url, $request->header('Authorization')];
    }
}
