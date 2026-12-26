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
use Semitexa\Core\Http\Client\HttpTransportKind;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Llm\Application\Service\AnthropicProvider;
use Semitexa\Llm\Application\Service\Failover\FailoverProvider;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\Http\ProviderHttp;
use Semitexa\Llm\Application\Service\OpenAiCompatibleProvider;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Contract\TriesModelsInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmRequest;

/** Each provider reached through a stored connection instead of its .env settings. */
final class ConnectedProvidersTest extends TestCase
{
    private const KEY = 'made-up-key-of-a-connection';
    private const KEY_OF_SETTINGS = 'made-up-key-of-the-settings';

    /** What each answers to a request for a reply, and to the question about its models. */
    private const ANSWERS = [
        GeminiProvider::class => ['{"candidates":[{"content":{"parts":[{"text":"hi"}]}}]}', '{"name":"models/one"}'],
        AnthropicProvider::class => ['{"content":[{"type":"text","text":"hi"}],"stop_reason":"end_turn"}', '{"id":"one"}'],
        OpenAiCompatibleProvider::class => ['{"choices":[{"message":{"content":"hi"}}]}', '{"id":"one"}'],
        RemoteOllamaProvider::class => ['{"message":{"content":"hi"}}', '{"models":[{"name":"one"},{"name":"two:latest"}]}'],
    ];

    /** @var array<string, mixed> */
    private array $geminiStatics = [];

    protected function setUp(): void
    {
        foreach (['cachedPrefixes', 'cacheRefusals'] as $name) {
            $property = new \ReflectionProperty(GeminiProvider::class, $name);
            $this->geminiStatics[$name] = $property->getValue();
            $property->setValue(null, []);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->geminiStatics as $name => $value) {
            (new \ReflectionProperty(GeminiProvider::class, $name))->setValue(null, $value);
        }
    }

    /** @return iterable<string, array{class-string<LlmProviderInterface&SupportsConnectionsInterface>, string, string, string}> class, the address its replies come from, that of its models, the header with the key */
    public static function providers(): iterable
    {
        yield 'gemini' => [GeminiProvider::class, '/models/one:generateContent', '/models/one', 'x-goog-api-key: ' . self::KEY];
        yield 'anthropic' => [AnthropicProvider::class, '/messages', '/models/one', 'x-api-key: ' . self::KEY];
        yield 'compatible' => [OpenAiCompatibleProvider::class, '/chat/completions', '/models/one', 'Authorization: Bearer ' . self::KEY];
        yield 'ollama' => [RemoteOllamaProvider::class, '/api/chat', '/api/tags', ''];
    }

    /** @param class-string<LlmProviderInterface&SupportsConnectionsInterface> $class */
    #[Test]
    #[DataProvider('providers')]
    public function a_connection_says_where_with_what_key_and_which_model(string $class, string $replies, string $models, string $header): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::ANSWERS[$class][0]), HttpResponse::make(200, self::ANSWERS[$class][1]));
        $shared = $this->provider($class, $http);

        $provider = $shared->withConnection($this->connection($class));
        $reply = $provider->complete(new LlmRequest('system', 'hi'));

        self::assertSame(['hi', true], [$reply->content, $provider->healthCheck()]);
        self::assertSame(['https://models.test/api', 'one', 'c1/1'], [$provider->baseUrl(), $provider->model(), $provider->connectionMark()]);
        self::assertSame(
            [['POST', 'https://models.test/api' . $replies], ['GET', 'https://models.test/api' . $models]],
            array_map(static fn (HttpRequest $r): array => [$r->method, $r->url], $http->recorded()),
        );
        $name = explode(':', $header)[0];
        foreach ($http->recorded() as $request) {
            self::assertSame($header === '' ? [] : [$header], $header === '' ? array_diff(array_keys($request->headers), ['Content-Type']) : [$name . ': ' . $request->header($name)]);
        }
        // The one the worker shares is as it was.
        self::assertSame(['https://settings.test', 'model-of-settings', ''], [$shared->baseUrl(), $shared->model(), $shared->connectionMark()]);
    }

    /** @param class-string<LlmProviderInterface&SupportsConnectionsInterface> $class */
    #[Test]
    #[DataProvider('providers')]
    public function without_an_address_it_is_the_provider_s_own_and_not_that_of_the_settings(string $class): void
    {
        $provider = $this->provider($class, new FakeHttpClient())->withConnection($this->connection($class, address: ''));

        self::assertSame([
            GeminiProvider::class => 'https://generativelanguage.googleapis.com/v1beta',
            AnthropicProvider::class => 'https://api.anthropic.com/v1',
            OpenAiCompatibleProvider::class => '',
            RemoteOllamaProvider::class => '',
        ][$class], $provider->baseUrl());
        self::assertSame($class::type()->address, $provider->baseUrl());
    }

    #[Test]
    public function through_a_connection_only_its_own_models_are_asked_for(): void
    {
        foreach ([GeminiProvider::class, AnthropicProvider::class, OpenAiCompatibleProvider::class] as $class) {
            $provider = $this->provider($class, new FakeHttpClient());
            $connected = $provider->withConnection($this->connection($class));

            self::assertSame(['two', 'one', 'other'], [$connected->withModel('two')->model(), $connected->withModel('other')->model(), $provider->withModel('other')->model()]);
            self::assertSame('c1/1', $connected->withModel('two')->connectionMark());
        }
    }

    /** A key that cannot be opened: the connection is named, not a setting nobody has. */
    #[Test]
    public function without_a_key_it_asks_nobody_and_names_the_connection(): void
    {
        foreach ([GeminiProvider::class, AnthropicProvider::class] as $class) {
            $http = new FakeHttpClient();
            $provider = $this->provider($class, $http)->withConnection($this->connection($class, key: null));
            $reply = $provider->complete(new LlmRequest('', 'hi'));

            self::assertSame(['The connection "Main" has no key that can be used.', LlmFailure::Unconfigured, LlmFailure::Unconfigured], [$reply->error, $reply->failure, $provider->refusal()]);
            $http->assertSentCount(0);
        }
    }

    /** Whether it needs one, the service decides. It is never sent the key of the settings: that one is for another address. */
    #[Test]
    public function a_service_that_may_need_no_key_is_asked_without_one(): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::ANSWERS[OpenAiCompatibleProvider::class][0]), HttpResponse::make(200, ''), HttpResponse::make(401, '{"error":{"message":"No auth credentials found","code":401}}'));
        $provider = $this->provider(OpenAiCompatibleProvider::class, $http)->withConnection($this->connection(OpenAiCompatibleProvider::class, key: null));

        self::assertSame(['hi', true, LlmFailure::Unauthorized], [$provider->complete(new LlmRequest('', 'hi'))->content, $provider->healthCheck(), $provider->trial('one')]);
        self::assertSame([null, null, null], array_map(static fn (HttpRequest $r): ?string => $r->header('Authorization'), $http->recorded()));
        self::assertSame([3, 0], [count($http->recorded()), substr_count(print_r($http->recorded(), true), self::KEY_OF_SETTINGS)]);
    }

    /** @return iterable<string, array{HttpResponse|HttpTransportException, ?LlmFailure}> */
    public static function answers(): iterable
    {
        yield 'there it is' => [HttpResponse::make(200, '{"name":"models/two","id":"two","models":[{"name":"two"}]}'), null];
        yield 'a key it does not know' => [HttpResponse::make(400, '{"error":{"code":400,"status":"INVALID_ARGUMENT","details":[{"reason":"API_KEY_INVALID"}]}}'), LlmFailure::Unauthorized];
        yield 'a key without the right' => [HttpResponse::make(401, '{"error":{"type":"authentication_error","message":"invalid x-api-key"}}'), LlmFailure::Unauthorized];
        yield 'no such model' => [HttpResponse::make(404, '{}'), LlmFailure::Unconfigured];
        yield 'an answer of somebody else' => [HttpResponse::make(200, '<html>Welcome</html>'), LlmFailure::Malformed];
        yield 'moved' => [HttpResponse::make(302, ''), LlmFailure::BadRequest];
        yield 'in trouble' => [HttpResponse::make(503, ''), LlmFailure::ServerError];
        yield 'nobody there' => [new HttpTransportException(HttpTransportKind::Connect, 'GET', 'https://models.test', 'Connection refused'), LlmFailure::Network];
        yield 'no word in time' => [new HttpTransportException(HttpTransportKind::Timeout, 'GET', 'https://models.test', 'Timed out'), LlmFailure::Timeout];
    }

    #[Test]
    #[DataProvider('answers')]
    public function a_refusal_says_of_what_kind_it_is(HttpResponse|HttpTransportException $answer, ?LlmFailure $expected): void
    {
        // A service of the OpenAI API is asked otherwise: OpenAiCompatibleProviderTest.
        foreach ([GeminiProvider::class, AnthropicProvider::class, RemoteOllamaProvider::class] as $class) {
            $http = (new FakeHttpClient())->queue($answer);

            self::assertSame($expected, $this->provider($class, $http)->withConnection($this->connection($class))->refusal('two'), $class);
            self::assertSame(
                ['https://models.test/api' . ($class === RemoteOllamaProvider::class ? '/api/tags' : '/models/two')],
                array_map(static fn (HttpRequest $r): string => $r->url, $http->recorded()),
                'asked once, and for that model',
            );
        }
    }

    #[Test]
    public function an_ollama_without_the_model_refuses_it(): void
    {
        $tags = HttpResponse::make(200, self::ANSWERS[RemoteOllamaProvider::class][1]);
        $provider = $this->provider(RemoteOllamaProvider::class, (new FakeHttpClient())->queue($tags, $tags, $tags))->withConnection($this->connection(RemoteOllamaProvider::class));

        self::assertSame([null, null, LlmFailure::Unconfigured], [$provider->refusal(), $provider->refusal('two'), $provider->refusal('three')]);
    }

    /** It has no address of its own to go to instead. */
    #[Test]
    public function an_ollama_nobody_said_the_address_of_asks_nobody(): void
    {
        $http = new FakeHttpClient();
        $provider = $this->provider(RemoteOllamaProvider::class, $http)->withConnection($this->connection(RemoteOllamaProvider::class, address: ''));
        $answer = $provider->complete(new LlmRequest('', 'hi'));

        self::assertSame([LlmFailure::Unconfigured, LlmFailure::Unconfigured, 'The connection "Main" has no address.'], [$provider->refusal(), $answer->failure, $answer->error]);
        $http->assertSentCount(0);
    }

    /** One account out of credit, or gone, says nothing of another's: each is set aside under its own mark. */
    #[Test]
    public function what_is_set_aside_is_one_connection_s_model(): void
    {
        foreach (array_keys(self::ANSWERS) as $class) {
            $provider = $this->provider($class, new FakeHttpClient());
            $keys = [
                FailoverProvider::benchKey($provider->withConnection($this->connection($class))),
                FailoverProvider::benchKey($provider->withConnection($this->connection($class, id: 'c2'))),
                FailoverProvider::benchKey($provider->withConnection($this->connection($class, revision: '2'))),
            ];

            self::assertSame([$provider->name() . ':one@https://models.test/api#c1/1', $provider->name() . ':one@https://models.test/api#c2/1', $provider->name() . ':one@https://models.test/api#c1/2'], $keys);
            self::assertSame($provider->name() . ':model-of-settings@https://settings.test', FailoverProvider::benchKey($provider));
        }
    }

    /** A cached prefix belongs to the account whose key made it: named with another's key it is not found, or worse. */
    #[Test]
    public function each_connection_has_its_own_cached_prefix(): void
    {
        $http = new FakeHttpClient();
        $http->when('POST', '#/cachedContents$#', HttpResponse::make(200, '{"name":"cachedContents/one"}'));
        $http->when('POST', '#:generateContent$#', HttpResponse::make(200, self::ANSWERS[GeminiProvider::class][0]));
        $shared = $this->provider(GeminiProvider::class, $http);
        $request = new LlmRequest('a system prompt long enough to be cached', 'hi');

        foreach ([['c1', 'made-up-key-one'], ['c1', 'made-up-key-one'], ['c2', 'made-up-key-two']] as [$id, $key]) {
            $shared->withConnection($this->connection(GeminiProvider::class, id: $id, key: $key))->complete($request);
        }
        $shared->complete($request);

        $made = array_values(array_filter($http->recorded(), static fn (HttpRequest $r): bool => str_ends_with($r->url, '/cachedContents')));
        self::assertSame(['made-up-key-one', 'made-up-key-two', self::KEY_OF_SETTINGS], array_map(static fn (HttpRequest $r): ?string => $r->header('x-goog-api-key'), $made));
    }

    /** The name of a cached prefix is kept where every worker reads it: one with the key in it is not taken, and the request goes out whole. */
    #[Test]
    public function a_cached_prefix_named_with_the_key_is_not_kept(): void
    {
        $http = (new FakeHttpClient())->queue(
            HttpResponse::make(200, '{"name":"cachedContents/' . self::KEY . '"}'),
            HttpResponse::make(200, self::ANSWERS[GeminiProvider::class][0]),
        );
        $reply = $this->provider(GeminiProvider::class, $http)->withConnection($this->connection(GeminiProvider::class))->complete(new LlmRequest('a system prompt long enough to be cached', 'hi'));

        self::assertSame(['hi', []], [$reply->content, (new \ReflectionProperty(GeminiProvider::class, 'cachedPrefixes'))->getValue()]);
        self::assertSame(
            ['/cachedContents' => ['model', 'systemInstruction', 'ttl'], '/models/one:generateContent' => ['contents', 'systemInstruction']],
            array_column(array_map(static fn (HttpRequest $r): array => [str_replace('https://models.test/api', '', $r->url), array_keys((array) json_decode($r->body, true))], $http->recorded()), 1, 0),
        );
    }

    /** What the settings' own provider has cached stays its own after an update: the same name as before. */
    #[Test]
    public function the_settings_prefix_is_named_as_before(): void
    {
        $provider = $this->provider(GeminiProvider::class, new FakeHttpClient());
        $name = (new \ReflectionMethod($provider, 'prefixFingerprint'))->invoke($provider, new LlmRequest('system', 'hi'));

        self::assertSame(sha1('model-of-settings|3600|system|'), $name);
    }

    /** Whoever answers may quote what they were sent, as it is or as JSON writes it: a key that is wrong here is right elsewhere. */
    #[Test]
    #[TestWith([400, 'made-up-key-of-a-connection', 'HTTP 400: {"error":{"message":"The key [key] is not valid, [key]."}}'])]
    #[TestWith([400, 'made/up/key', 'HTTP 400: {"error":{"message":"The key [key] is not valid, [key]."}}'])]
    #[TestWith([400, 'short', 'HTTP 400: {"error":{"message":"The key [key] is not valid, [key]."}}'])]
    #[TestWith([400, 'ends-in-"', 'HTTP 400: {"error":{"message":"The key [key] is not valid, [key]."}}'])]
    #[TestWith([400, 'ends-in-\\', 'HTTP 400: {"error":{"message":"The key [key] is not valid, [key]."}}'])]
    public function a_provider_that_quotes_the_key_does_not_bring_it_into_the_error(int $status, #[\SensitiveParameter] string $key, string $expected): void
    {
        foreach ([GeminiProvider::class, AnthropicProvider::class] as $class) {
            foreach ([$key, substr((string) json_encode($key), 1, -1)] as $quoted) {
                $refusal = HttpResponse::make($status, sprintf('{"error":{"message":"The key %1$s is not valid, %1$s."}}', $quoted));
                $reply = $this->provider($class, (new FakeHttpClient())->queue($refusal))->withConnection($this->connection($class, key: $key))->complete(new LlmRequest('', 'hi'));

                self::assertSame($expected, $reply->error);
            }
        }
    }

    /** Services show the ends of a key they refuse. The other words stay: they say what is wrong with it. */
    #[Test]
    #[TestWith(['Incorrect API key provided: made-up-****************tion. It expired.', 'Incorrect API key provided: [key]. It expired.'])]
    #[TestWith(['Received API Key = ma...tion, Key Hash = 0', 'Received API Key = [key], Key Hash = 0'])]
    #[TestWith(['Your api key: ****tion is invalid', 'Your api key: [key] is invalid'])]
    #[TestWith(['made-up…: no such key; "•••on" neither', '[key]: no such key; "[key]" neither'])]
    #[TestWith(['The keys XXXXXXXXXXXXtion and made-up-key-xxxx differ', 'The keys [key] and [key] differ'])]
    #[TestWith(['Wait... or see m...n, ** and a...onnection', 'Wait... or see m...n, ** and a[key]'])]
    #[TestWith(['Ask for ma*on or ma..on: made...', 'Ask for ma*on or ma..on: [key]'])]
    #[TestWith(['No key made-u...tion; key ending in "tion", ends with tion, last 4: tion. It ends with a line', 'No key [key]; key [key]", [key], [key]. It ends with a line'])]
    #[TestWith(['Key ending in ...tion, ends with: …tion, last 4 **** tion', 'Key [key], [key], [key]'])]
    #[TestWith(['It is not m...n', 'It is not m...n'])]
    public function a_provider_that_shows_the_ends_of_the_key_does_not_bring_them_into_the_error(string $said, string $expected): void
    {
        $body = static fn (string $message): string => (string) json_encode(['error' => ['type' => 'authentication_error', 'message' => $message]]);
        foreach ([GeminiProvider::class => $body($expected), AnthropicProvider::class => 'authentication_error: ' . $expected, OpenAiCompatibleProvider::class => $expected] as $class => $error) {
            $reply = $this->provider($class, (new FakeHttpClient())->queue(HttpResponse::make(401, $body($said))))->withConnection($this->connection($class))->complete(new LlmRequest('', 'hi'));

            self::assertSame(['HTTP 401: ' . $error, LlmFailure::Unauthorized], [$reply->error, $reply->failure]);
        }
    }

    /** A key with a sign that JSON writes otherwise is looked for in both forms, whole ones first: "up-" begins this one too. */
    #[Test]
    #[TestWith(['No such key: up-made/up-***. It expired.', 'No such key: [key]***. It expired.'])]
    #[TestWith(['No such key: up-made\\/up-***. It expired.', 'No such key: [key]***. It expired.'])]
    #[TestWith(['No such key: up-made/u...e/up-, or up-made\\/u...e\\/up-', 'No such key: [key], or [key]'])]
    public function a_key_is_found_as_it_is_and_as_json_writes_it(string $said, string $expected): void
    {
        self::assertSame($expected, ProviderHttp::withoutKey($said, 'up-made/up-'));
    }

    #[Test]
    public function what_cannot_be_searched_for_the_key_is_not_repeated(): void
    {
        self::assertSame('No [key]', ProviderHttp::withoutKey('No made-' . str_repeat('•', 100_000) . 'tion', self::KEY));

        $before = (string) ini_set('pcre.backtrack_limit', '1');
        try {
            self::assertSame('[not repeated: it could not be searched for the key]', ProviderHttp::withoutKey('No made-...tion', self::KEY));
            self::assertSame('No made-...tion', ProviderHttp::withoutKey('No made-...tion', ''), 'a server without a key has nothing to hide');
        } finally {
            ini_set('pcre.backtrack_limit', $before);
        }
    }

    /** An answer can be a whole page: a worker that looks for the key in it serves nobody meanwhile. */
    #[Test]
    public function a_long_page_is_searched_for_the_ends_of_the_key_in_no_time(): void
    {
        $page = str_repeat('const all = [...first, ...second]; /** all of it **/ ', 20_000) . str_repeat('sk ', 600_000);
        $began = hrtime(true);

        // Some fifty times what it takes. Trying each length of the key at each such place took minutes.
        self::assertSame($page . '[key]', ProviderHttp::withoutKey($page . 'sk-...wxyz', 'sk-' . str_repeat('aB3', 330) . 'wxyz'));
        self::assertLessThan(5.0, (hrtime(true) - $began) / 1e9);
    }

    /** Nor are an error's own words, which are quoted apart from the rest. */
    #[Test]
    public function the_words_of_an_error_are_without_the_key(): void
    {
        foreach ([AnthropicProvider::class => 'authentication_error: invalid key: [key]', OpenAiCompatibleProvider::class => 'invalid key: [key]'] as $class => $words) {
            $refusal = HttpResponse::make(400, '{"error":{"type":"authentication_error","message":"invalid key: ' . self::KEY . '"}}');
            $reply = $this->provider($class, (new FakeHttpClient())->queue($refusal))->withConnection($this->connection($class))->complete(new LlmRequest('', 'hi'));

            self::assertSame('HTTP 400: ' . $words, $reply->error);
        }
    }

    /**
     * A provider refuses with a good status as well, and says why in a word of its own.
     *
     * @param class-string<LlmProviderInterface&SupportsConnectionsInterface> $class
     */
    #[Test]
    #[TestWith([GeminiProvider::class, '{"promptFeedback":{"blockReason":"%s"}}', 'Prompt blocked by Gemini: [key]', LlmFailure::Refused])]
    #[TestWith([GeminiProvider::class, '{"candidates":[{"finishReason":"%s"}]}', 'Gemini returned no content (finishReason: [key])', LlmFailure::Malformed])]
    #[TestWith([AnthropicProvider::class, '{"content":[],"stop_reason":"refusal","stop_details":{"category":"%s"}}', 'Claude declined the request (refusal: [key])', LlmFailure::Refused])]
    #[TestWith([AnthropicProvider::class, '{"content":[],"stop_reason":"%s"}', 'Claude returned no content (stop_reason: [key])', LlmFailure::Malformed])]
    #[TestWith([OpenAiCompatibleProvider::class, '{"choices":[{"message":{"refusal":"%s"}}]}', 'The model declined the request: [key]', LlmFailure::Refused])]
    #[TestWith([OpenAiCompatibleProvider::class, '{"choices":[{"message":{"content":""},"finish_reason":"%s"}]}', 'The model gave no answer (finish_reason: [key])', LlmFailure::Malformed])]
    #[TestWith([OpenAiCompatibleProvider::class, '{"choices":[{"message":{"tool_calls":[{"function":{"name":"%s","arguments":"{"}}]}}]}', 'The model called [key] with arguments that cannot be read (finish_reason: unknown)', LlmFailure::Malformed])]
    #[TestWith([OpenAiCompatibleProvider::class, '{"error":"Bad header: Bearer %s"}', 'The service answered with an error: Bad header: Bearer [key]', LlmFailure::Malformed])]
    public function a_failure_with_a_good_status_is_without_the_key(string $class, string $answer, string $error, LlmFailure $failure): void
    {
        $provider = $this->provider($class, (new FakeHttpClient())->queue(HttpResponse::make(200, sprintf($answer, self::KEY)), HttpResponse::make(200, sprintf($answer, self::KEY_OF_SETTINGS))));

        foreach ([$provider->withConnection($this->connection($class)), $provider] as $asked) {
            $reply = $asked->complete(new LlmRequest('', 'hi', tools: [['name' => 'now', 'description' => '']]));

            self::assertSame([false, '', null, $error, $failure], [$reply->success, $reply->content, $reply->toolCall, $reply->error, $reply->failure]);
            self::assertGreaterThan(0.0, $reply->latencyMs);
        }
    }

    /** Only the beginning of an answer is quoted: a key over the edge would leave a part of itself there. */
    #[Test]
    public function a_key_over_the_edge_of_what_is_quoted_leaves_nothing(): void
    {
        foreach ([GeminiProvider::class, AnthropicProvider::class, OpenAiCompatibleProvider::class] as $class) {
            $refusal = HttpResponse::make(400, str_repeat('x', 290) . self::KEY);
            $reply = $this->provider($class, (new FakeHttpClient())->queue($refusal))->withConnection($this->connection($class))->complete(new LlmRequest('', 'hi'));

            self::assertSame('HTTP 400: ' . str_repeat('x', 290) . '[key]', $reply->error);
        }
    }

    /**
     * What an answer says is read from all of it: a key may be a part of the very words a failure is known by.
     *
     * @param class-string<LlmProviderInterface&SupportsConnectionsInterface> $class
     */
    #[Test]
    #[TestWith([AnthropicProvider::class, 'a', '{"error":{"type":"authentication_error","message":"invalid x-api-key"}}'])]
    #[TestWith([GeminiProvider::class, 'API', '{"error":{"status":"INVALID_ARGUMENT","details":[{"reason":"API_KEY_INVALID"}]}}'])]
    #[TestWith([OpenAiCompatibleProvider::class, 'a', '{"error":{"type":"authentication_error","message":"invalid"}}'])]
    public function a_failure_is_known_whatever_the_key_is(string $class, #[\SensitiveParameter] string $key, string $body): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(400, $body), HttpResponse::make(400, $body));
        $provider = $this->provider($class, $http)->withConnection($this->connection($class, key: $key));

        self::assertSame([LlmFailure::Unauthorized, LlmFailure::Unauthorized], [$provider->complete(new LlmRequest('', 'hi'))->failure, $provider instanceof TriesModelsInterface ? $provider->trial('one') : $provider->refusal()]);
    }

    /**
     * A reply is what the model said, whatever the key looks like there or as JSON writes it.
     *
     * @param class-string<LlmProviderInterface&SupportsConnectionsInterface> $class
     */
    #[Test]
    #[TestWith([AnthropicProvider::class, '{"content":[{"type":"text","text":%s}]}'])]
    #[TestWith([GeminiProvider::class, '{"candidates":[{"content":{"parts":[{"text":%s}]}}]}'])]
    #[TestWith([OpenAiCompatibleProvider::class, '{"choices":[{"message":{"content":%s}}]}'])]
    public function a_reply_is_as_the_model_gave_it(string $class, string $answer): void
    {
        foreach (['ends-in-\\', 'ends-in-"', 'test', self::KEY] as $key) {
            $said = 'You said ' . $key . ', and it is a test.';
            $http = (new FakeHttpClient())->queue(HttpResponse::make(200, sprintf($answer, json_encode($said))));
            $reply = $this->provider($class, $http)->withConnection($this->connection($class, key: $key))->complete(new LlmRequest('', 'hi'));

            self::assertSame([true, $said], [$reply->success, $reply->content]);
        }
    }

    /** A server at a wrong address may show the whole request it got, and call it a success: that is no reply, and nothing of it is quoted. */
    #[Test]
    public function a_page_that_shows_the_request_is_not_quoted(): void
    {
        $answers = [];
        foreach ([AnthropicProvider::class, GeminiProvider::class, OpenAiCompatibleProvider::class] as $class) {
            foreach (['x-api-key: ' . self::KEY, '{"x-api-key":"' . self::KEY . '"}'] as $page) {
                $reply = $this->provider($class, (new FakeHttpClient())->queue(HttpResponse::make(200, $page)))->withConnection($this->connection($class))->complete(new LlmRequest('', 'hi'));
                $answers[] = [$reply->success, $reply->failure, $reply->content, $reply->error];
            }
        }

        self::assertSame([
            [false, LlmFailure::Malformed, '', 'Invalid response structure from Claude'],
            [false, LlmFailure::Malformed, '', 'Invalid response structure from Claude'],
            [false, LlmFailure::Malformed, '', 'Invalid response structure from Gemini'],
            [false, LlmFailure::Malformed, '', 'Gemini returned no content (finishReason: unknown)'],
            [false, LlmFailure::Malformed, '', 'Invalid response structure: this is no answer of the OpenAI API'],
            [false, LlmFailure::Malformed, '', 'Invalid response structure: this is no answer of the OpenAI API'],
        ], $answers);
    }

    /** @param class-string<LlmProviderInterface&SupportsConnectionsInterface> $class */
    private function connection(string $class, string $address = 'https://models.test/api/', #[\SensitiveParameter] ?string $key = self::KEY, string $id = 'c1', string $revision = '1'): LlmConnection
    {
        return new LlmConnection($id, $class::type()->name, 'Main', ['one', 'two'], $address, $key, revision: $revision);
    }

    /**
     * As the container makes it of .env.
     *
     * @template T of LlmProviderInterface&SupportsConnectionsInterface
     * @param class-string<T> $class
     * @return T
     */
    private function provider(string $class, FakeHttpClient $http): object
    {
        $provider = new $class();
        $settings = ['http' => $http, 'baseUrl' => 'https://settings.test', 'model' => 'model-of-settings', 'timeout' => 9, 'maxRetries' => 0, 'connectTimeout' => 2]
            + ($class === RemoteOllamaProvider::class ? [] : ['apiKey' => self::KEY_OF_SETTINGS])
            + ($class === GeminiProvider::class ? ['contextCache' => true, 'contextCacheTtl' => 3600, 'contextCacheMinChars' => 20] : [])
            + ($class === AnthropicProvider::class ? ['maxTokens' => 100, 'effort' => ''] : []);
        foreach ($settings as $name => $value) {
            (new \ReflectionProperty($class, $name))->setValue($provider, $value);
        }

        return $provider;
    }
}
