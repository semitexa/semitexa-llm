<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Http\Client\HttpTransportKind;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Llm\Application\Service\AnthropicProvider;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Application\Service\OpenAiCompatibleProvider;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmConnectionRefusal;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/** What is sent to a service that speaks the OpenAI chat API, and what is read of its answers: each known shape of them. */
final class OpenAiCompatibleProviderTest extends TestCase
{
    private const OK = '{"choices":[{"message":{"role":"assistant","content":"hi"},"finish_reason":"stop"}]}';

    private const TOOL = ['name' => 'open_app', 'description' => 'Opens an app', 'parameters' => [
        'type' => 'OBJECT',
        'properties' => ['name' => ['type' => 'STRING', 'enum' => ['notes', 'tasks']], 'at' => ['type' => 'INTEGER', 'nullable' => true]],
        'required' => ['name'],
        'propertyOrdering' => ['name', 'at'],
    ]];

    #[Test]
    public function a_conversation_goes_out_as_the_api_takes_it_and_its_answer_is_read(): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, '{"choices":[{"message":{"content":"Привіт","reasoning_content":"The user greets"},"finish_reason":"stop"}],"usage":{"prompt_tokens":12,"completion_tokens":3,"prompt_tokens_details":{"cached_tokens":8}}}'));
        $history = [['role' => 'model', 'content' => 'Hello, I am here'], ['role' => 'user', 'content' => 'first'], ['role' => 'user', 'content' => 'second'], ['role' => 'assistant', 'content' => ' '], ['role' => 'assistant', 'content' => 'yes']];

        $answer = $this->provider($http)->complete(new LlmRequest('Be kind/brief', 'Скажи', $history));

        self::assertSame(['Привіт', true, null, null, 3, 12, 8], [$answer->content, $answer->success, $answer->error, $answer->toolCall, $answer->tokensUsed, $answer->promptTokens, $answer->cachedTokens]);
        [$request] = $http->recorded();
        self::assertSame(['POST', 'https://ai.test/v1/chat/completions', 'Bearer made-up-key', 'application/json'], [$request->method, $request->url, $request->header('Authorization'), $request->header('Content-Type')]);
        self::assertSame(
            '{"model":"org/one","messages":[{"role":"system","content":"Be kind/brief"},{"role":"user","content":"[conversation start]"},{"role":"assistant","content":"Hello, I am here"},'
            . '{"role":"user","content":"first\n\nsecond"},{"role":"assistant","content":"yes"},{"role":"user","content":"Скажи"}]}',
            $request->body,
        );
        self::assertSame([120.0, 5.0, 3], [$http->recordedOptions()[0]->timeout, $http->recordedOptions()[0]->connectTimeout, $http->recordedOptions()[0]->retry->maxAttempts]);
    }

    /** Callers pass on what they were given: a blank message, a letter cut in half. */
    #[Test]
    public function a_message_that_is_blank_or_broken_is_sent_all_the_same(): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::OK), HttpResponse::make(200, self::OK));
        $provider = $this->provider($http);

        self::assertSame([true, true], [$provider->complete(new LlmRequest('', ' '))->success, $provider->complete(new LlmRequest('', "Так\xD0"))->success]);
        self::assertSame(
            ['{"model":"org/one","messages":[{"role":"user","content":"[conversation start]"}]}', '{"model":"org/one","messages":[{"role":"user","content":"Так' . "\u{FFFD}" . '"}]}'],
            [$http->recorded()[0]->body, $http->recorded()[1]->body],
        );
    }

    /** A server of one's own often asks for none, and some answer 401 to an empty one. */
    #[Test]
    public function without_a_key_none_is_sent(): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::OK), HttpResponse::make(404, ''));
        $provider = $this->provider($http, ['apiKey' => '']);

        self::assertSame(['hi', true], [$provider->complete(new LlmRequest('', 'hi'))->content, $provider->healthCheck()]);
        self::assertSame([null, null], [$http->recorded()[0]->header('Authorization'), $http->recorded()[1]->header('Authorization')]);
        self::assertSame('{"model":"org/one","messages":[{"role":"user","content":"hi"}]}', $http->recorded()[0]->body);
    }

    #[Test]
    public function tools_go_out_as_functions_with_a_json_schema(): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::OK));

        $this->provider($http)->complete(new LlmRequest('', 'open notes', tools: [self::TOOL, ['name' => 'now', 'description' => ''], ['name' => 'here', 'description' => 'Where', 'parameters' => ['type' => 'OBJECT', 'properties' => []]]]));

        self::assertSame(
            '{"model":"org/one","messages":[{"role":"user","content":"open notes"}],"tools":['
            . '{"type":"function","function":{"name":"open_app","description":"Opens an app","parameters":{"type":"object","properties":{"name":{"type":"string","enum":["notes","tasks"]},"at":{"type":["integer","null"]}},"required":["name"]}}},'
            . '{"type":"function","function":{"name":"now","description":"","parameters":{"type":"object","properties":{}}}},'
            . '{"type":"function","function":{"name":"here","description":"Where","parameters":{"type":"object","properties":{}}}}]}',
            $http->recorded()[0]->body,
        );
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function arguments(): iterable
    {
        yield 'JSON in a string' => ['"{\"name\":\"notes\",\"at\":2}"', ['name' => 'notes', 'at' => 2]];
        yield 'the map itself' => ['{"name":"notes"}', ['name' => 'notes']];
        yield 'nothing in a string' => ['" "', []];
        yield 'null in a string' => ['"null"', []];
        yield 'nothing at all' => ['null', []];
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[DataProvider('arguments')]
    public function a_call_of_a_tool_is_read_whichever_way_its_arguments_come(string $written, array $arguments): void
    {
        $answer = $this->answerTo(200, '{"choices":[{"message":{"content":null,"tool_calls":[{"id":"1","type":"function","function":{"name":"open_app","arguments":' . $written . '}},{"function":{"name":"second","arguments":"{}"}}]},"finish_reason":"tool_calls"}]}', [self::TOOL]);

        self::assertSame([true, '', ['name' => 'open_app', 'arguments' => $arguments]], [$answer->success, $answer->content, $answer->toolCall]);
    }

    /** Run without them, a tool would do something nobody asked for. */
    #[Test]
    #[TestWith(['"{\"name\":\"no"', 'length'])]
    #[TestWith(['"notes"', 'tool_calls'])]
    #[TestWith(['7', 'tool_calls'])]
    #[TestWith(['"[\"notes\"]"', 'tool_calls'])]
    #[TestWith(['["notes"]', 'tool_calls'])]
    public function a_call_whose_arguments_cannot_be_read_is_a_failure(string $written, string $ended): void
    {
        $answer = $this->answerTo(200, '{"choices":[{"message":{"content":"Opening","tool_calls":[{"function":{"name":"open_app","arguments":' . $written . '}}]},"finish_reason":"' . $ended . '"}]}', [self::TOOL]);

        self::assertSame([false, null, LlmFailure::Malformed, "The model called open_app with arguments that cannot be read (finish_reason: {$ended})"], [$answer->success, $answer->toolCall, $answer->failure, $answer->error]);
    }

    /** Nobody would run it, and a reserve may answer in words. */
    #[Test]
    #[TestWith(['null', false, '', LlmFailure::Malformed])]
    #[TestWith(['"It is noon"', true, 'It is noon', null])]
    public function a_call_nobody_offered_tools_for_is_no_answer(string $text, bool $success, string $content, ?LlmFailure $failure): void
    {
        $answer = $this->answerTo(200, '{"choices":[{"message":{"content":' . $text . ',"tool_calls":[{"function":{"name":"open_app","arguments":"{}"}}]},"finish_reason":"tool_calls"}]}');

        self::assertSame([$success, $content, null, $failure], [$answer->success, $answer->content, $answer->toolCall, $answer->failure]);
    }

    /** A schema may be one of several, and each is written in the same dialect. */
    #[Test]
    #[TestWith(['anyOf'])]
    #[TestWith(['oneOf'])]
    #[TestWith(['allOf'])]
    public function a_schema_among_several_is_translated_too(string $of): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::OK));
        $either = [['type' => 'STRING', 'nullable' => true], ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER']]];

        $this->provider($http)->complete(new LlmRequest('', 'when', tools: [['name' => 'find', 'description' => '', 'parameters' => ['type' => 'OBJECT', 'properties' => ['day' => [$of => $either]]]]]));

        self::assertStringContainsString('"properties":{"day":{"' . $of . '":[{"type":["string","null"]},{"type":"array","items":{"type":"integer"}}]}}', $http->recorded()[0]->body);
    }

    /** A model that thinks aloud gives a list, and its thinking is no part of the answer. */
    #[Test]
    public function the_text_is_read_out_of_a_list_of_parts(): void
    {
        $answer = $this->answerTo(200, '{"choices":[{"message":{"refusal":"","content":[{"type":"thinking","thinking":[{"type":"text","text":"Hm"}],"text":"Hm"},{"type":"text","text":"Yes, "},"stray",{"type":"text","text":"it is"}]},"finish_reason":"stop"}]}');

        self::assertSame([true, 'Yes, it is'], [$answer->success, $answer->content]);
    }

    #[Test]
    public function a_cap_and_a_limit_of_time_are_kept_by_a_clone(): void
    {
        $http = (new FakeHttpClient())->queue(...array_fill(0, 4, HttpResponse::make(200, self::OK)));
        $provider = $this->provider($http);
        $capped = $provider->withLimits(9, 1, maxTokens: 300, thinking: false);

        foreach ([$capped, $provider, $provider->withoutRetries(), $provider->withLimits(0, -1, maxTokens: 0)] as $asked) {
            $asked->complete(new LlmRequest('', 'hi'));
        }

        // The cap and nothing else: a service may refuse what it does not know.
        self::assertSame(
            [[9.0, 2, ',"max_tokens":300}'], [120.0, 3, '}'], [120.0, 1, '}'], [1.0, 1, ',"max_tokens":1}']],
            array_map(static fn (HttpRequest $sent, HttpCallOptions $how): array => [$how->timeout, $how->retry->maxAttempts, str_replace('{"model":"org/one","messages":[{"role":"user","content":"hi"}]', '', $sent->body)], $http->recorded(), $http->recordedOptions()),
        );
    }

    /** @return iterable<string, array{int, string, LlmFailure, string}> */
    public static function errors(): iterable
    {
        yield 'as OpenAI writes it' => [401, '{"error":{"message":"Incorrect API key provided","type":"invalid_request_error","param":null,"code":"invalid_api_key"}}', LlmFailure::Unauthorized, 'HTTP 401: Incorrect API key provided'];
        yield 'at the root, as Mistral does' => [422, '{"object":"error","message":"Invalid model: one","type":"invalid_model","param":null,"code":"1500"}', LlmFailure::BadRequest, 'HTTP 422: Invalid model: one'];
        yield 'in one word' => [404, '{"error":"model \"one\" not found"}', LlmFailure::Unconfigured, 'HTTP 404: model "one" not found'];
        yield 'under detail' => [404, '{"detail":"Not Found"}', LlmFailure::Unconfigured, 'HTTP 404: Not Found'];
        yield 'in a list nobody knows' => [422, '{"detail":[{"loc":["body"]}]}', LlmFailure::BadRequest, 'HTTP 422: {"detail":[{"loc":["body"]}]}'];
        yield 'as a page' => [502, '<html>' . str_repeat('x', 400), LlmFailure::ServerError, 'HTTP 502: <html>' . str_repeat('x', 294)];
        yield 'as nothing' => [500, '', LlmFailure::ServerError, 'HTTP 500'];
        yield 'no money, by the status' => [402, '{"error":{"code":402,"message":"Insufficient credits"}}', LlmFailure::NoCredit, 'HTTP 402: Insufficient credits'];
        yield 'no money, by the code' => [429, '{"error":{"message":"You exceeded your current quota","type":"insufficient_quota","code":"credit_balance_exhausted"}}', LlmFailure::NoCredit, 'HTTP 429: You exceeded your current quota'];
        yield 'too many requests' => [429, '{"error":{"message":"Rate limit reached for one","type":"requests","code":"rate_limit_exceeded"}}', LlmFailure::RateLimited, 'HTTP 429: Rate limit reached for one'];
        yield 'moved' => [301, '', LlmFailure::BadRequest, 'HTTP 301'];
    }

    #[Test]
    #[DataProvider('errors')]
    public function an_error_is_of_the_same_kinds_as_everywhere_and_in_the_service_s_words(int $status, string $body, LlmFailure $kind, string $error): void
    {
        $answer = $this->answerTo($status, $body);

        self::assertSame([false, '', $kind, $error], [$answer->success, $answer->content, $answer->failure, $answer->error]);
        self::assertGreaterThan(0.0, $answer->latencyMs);
    }

    /** A router has said 200 by the time the model behind it fails. Its code says of what kind that is; without one it is no answer. */
    #[Test]
    #[TestWith(['{"error":{"code":502,"message":"Upstream is down"}}', LlmFailure::ServerError, 'Upstream is down'])]
    #[TestWith(['{"choices":[{"message":{"content":"It is"},"finish_reason":"error","error":{"code":429,"message":"Too many"}}]}', LlmFailure::RateLimited, 'Too many'])]
    #[TestWith(['{"error":"Unknown method"}', LlmFailure::Malformed, 'Unknown method'])]
    #[TestWith(['{"error":{"code":200,"message":"Odd"}}', LlmFailure::Malformed, 'Odd'])]
    #[TestWith(['{"error":{"code":403,"message":"Flagged","metadata":{"flagged_input":"…"}}}', LlmFailure::Refused, 'Flagged'])]
    #[TestWith(['{"choices":[{"message":{"content":"Your daily plan is"},"finish_reason":"error","error":{"code":429,"message":"Too many"}}]}', LlmFailure::RateLimited, 'Too many'])]
    #[TestWith(['{"error":{"code":404,"message":"No such model"}}', LlmFailure::Unconfigured, 'No such model'])]
    public function an_error_that_comes_as_a_success_is_an_error(string $body, LlmFailure $kind, string $words): void
    {
        $answer = $this->answerTo(200, $body);

        self::assertSame([false, '', $kind, 'The service answered with an error: ' . $words], [$answer->success, $answer->content, $answer->failure, $answer->error]);
    }

    /** A router answers so when nobody who serves the model takes tools. The model is not gone for that: set aside, it would be missing from every other call. */
    #[Test]
    #[TestWith([404, '{"error":{"message":"No endpoints found"}}', LlmFailure::BadRequest])]
    #[TestWith([200, '{"error":{"code":404,"message":"No endpoints found"}}', LlmFailure::BadRequest])]
    #[TestWith([503, '{"error":{"message":"Down"}}', LlmFailure::ServerError])]
    #[TestWith([200, '{"error":{"code":402,"message":"No credit"}}', LlmFailure::NoCredit])]
    public function a_model_that_is_not_found_for_a_request_with_tools_is_not_set_aside(int $status, string $body, LlmFailure $kind): void
    {
        $provider = $this->provider((new FakeHttpClient())->queue(HttpResponse::make($status, $body)));

        self::assertSame($kind, $provider->complete(new LlmRequest('', 'hi', tools: [['name' => 'open_app', 'description' => 'Opens an app']]))->failure);
    }

    /** @return iterable<string, array{string, LlmFailure, string}> */
    public static function uselessAnswers(): iterable
    {
        yield 'it declined' => ['{"choices":[{"message":{"content":null,"refusal":"I cannot help with that"},"finish_reason":"stop"}]}', LlmFailure::Refused, 'The model declined the request: I cannot help with that'];
        yield 'it was stopped' => ['{"choices":[{"message":{"content":"Half of","refusal":null},"finish_reason":"content_filter"}]}', LlmFailure::Refused, 'The model declined the request (content_filter)'];
        yield 'it only thought' => ['{"choices":[{"message":{"content":"","reasoning":"Let me see"},"finish_reason":"length"}]}', LlmFailure::Malformed, 'The model gave no answer (finish_reason: length)'];
        yield 'nobody said why' => ['{"choices":[{"message":{"tool_calls":[]}}]}', LlmFailure::Malformed, 'The model gave no answer (finish_reason: unknown)'];
        yield 'a call of nothing' => ['{"choices":[{"message":{"tool_calls":[{"function":{"arguments":"{}"}}]},"finish_reason":"tool_calls"}]}', LlmFailure::Malformed, 'The model gave no answer (finish_reason: tool_calls)'];
        yield 'no choice' => ['{"choices":[]}', LlmFailure::Malformed, 'Invalid response structure: this is no answer of the OpenAI API'];
        yield 'another service' => ['<html>Welcome</html>', LlmFailure::Malformed, 'Invalid response structure: this is no answer of the OpenAI API'];
    }

    #[Test]
    #[DataProvider('uselessAnswers')]
    public function an_answer_with_nothing_to_use_in_it_is_a_failure(string $body, LlmFailure $kind, string $error): void
    {
        $answer = $this->answerTo(200, $body, [self::TOOL]);

        self::assertSame([false, '', $kind, $error], [$answer->success, $answer->content, $answer->failure, $answer->error]);
    }

    /** What is free is no proof: a list of models that anybody may read says nothing of the key. */
    #[Test]
    public function a_model_is_asked_a_question_to_see_whether_it_would_serve(): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::OK), HttpResponse::make(200, self::OK));
        $provider = $this->provider($http)->withLimits(3, 2, maxTokens: 5);

        self::assertSame([null, null], [$provider->trial('two'), $provider->trial('org/one')]);
        self::assertSame(['org/one', 5], [$provider->model(), (new \ReflectionProperty($provider, 'maxTokens'))->getValue($provider)], 'the one that was asked is as it was');
        self::assertSame(
            ['{"model":"two","messages":[{"role":"user","content":"Answer with one word: OK"}]}', '{"model":"org/one","messages":[{"role":"user","content":"Answer with one word: OK"}]}'],
            [$http->recorded()[0]->body, $http->recorded()[1]->body],
        );
        self::assertSame([60.0, 1], [$http->recordedOptions()[0]->timeout, $http->recordedOptions()[0]->retry->maxAttempts]);
    }

    /** @return iterable<string, array{HttpResponse|HttpTransportException, LlmFailure}> */
    public static function refusals(): iterable
    {
        yield 'a wrong key' => [HttpResponse::make(401, ''), LlmFailure::Unauthorized];
        yield 'no money' => [HttpResponse::make(402, ''), LlmFailure::NoCredit];
        yield 'no such model' => [HttpResponse::make(404, ''), LlmFailure::Unconfigured];
        yield 'a model that does not chat' => [HttpResponse::make(400, '{"error":{"message":"This is not a chat model"}}'), LlmFailure::Unconfigured];
        yield 'another service' => [HttpResponse::make(200, '<html>Welcome</html>'), LlmFailure::Malformed];
        yield 'in trouble' => [HttpResponse::make(503, ''), LlmFailure::ServerError];
        yield 'no word in time' => [new HttpTransportException(HttpTransportKind::Timeout, 'POST', 'https://ai.test', 'Timed out'), LlmFailure::Timeout];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function a_model_that_would_not_serve_says_why(HttpResponse|HttpTransportException $answer, LlmFailure $kind): void
    {
        self::assertSame($kind, $this->provider((new FakeHttpClient())->queue($answer))->trial('org/one'));
    }

    /** Asked before every call, so for nothing. The service may have no such address, and a key may be good for answers alone: an answer it is all the same. */
    #[Test]
    #[TestWith([200, null])]
    #[TestWith([404, null])]
    #[TestWith([403, null])]
    #[TestWith([429, null])]
    #[TestWith([401, null])]
    #[TestWith([501, null])]
    #[TestWith([500, LlmFailure::ServerError])]
    #[TestWith([503, LlmFailure::ServerError])]
    public function it_would_serve_when_somebody_answers_there(int $status, ?LlmFailure $refusal): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make($status, ''), HttpResponse::make($status, ''));
        $provider = $this->provider($http);

        self::assertSame([$refusal, $refusal === null], [$provider->refusal('a/b'), $provider->healthCheck()]);
        self::assertSame(
            ['GET https://ai.test/v1/models/a%2Fb', 'GET https://ai.test/v1/models/org%2Fone', 'Bearer made-up-key'],
            [$http->recorded()[0]->method . ' ' . $http->recorded()[0]->url, $http->recorded()[1]->method . ' ' . $http->recorded()[1]->url, $http->recorded()[0]->header('Authorization')],
        );
        self::assertSame([5.0, 5.0], [$http->recordedOptions()[0]->timeout, $http->recordedOptions()[0]->connectTimeout]);
    }

    #[Test]
    public function it_would_not_serve_when_nobody_answers(): void
    {
        self::assertSame(LlmFailure::Network, $this->provider((new FakeHttpClient())->queue(new HttpTransportException(HttpTransportKind::Connect, 'GET', 'https://ai.test', 'Connection refused')))->refusal());
    }

    /**
     * It has no address and no model of its own to go to instead.
     *
     * @param array<string, mixed> $settings
     */
    #[Test]
    #[TestWith([['baseUrl' => ' '], 'OPENAI_COMPATIBLE_BASE_URL is not set.'])]
    #[TestWith([['model' => ''], 'OPENAI_COMPATIBLE_MODEL is not set.'])]
    public function without_an_address_or_a_model_nobody_is_asked(array $settings, string $error): void
    {
        $http = new FakeHttpClient();
        $provider = $this->provider($http, $settings);
        $answer = $provider->complete(new LlmRequest('', 'hi'));

        self::assertSame([$error, LlmFailure::Unconfigured, LlmFailure::Unconfigured, false, LlmFailure::Unconfigured], [$answer->error, $answer->failure, $provider->refusal(), $provider->healthCheck(), $provider->trial($provider->model())]);
        $http->assertSentCount(0);
    }

    #[Test]
    public function a_connection_without_an_address_is_named(): void
    {
        $http = new FakeHttpClient();
        $answer = $this->provider($http)->withConnection(new LlmConnection('c1', 'openai_compatible', 'Main', ['one']))->complete(new LlmRequest('', 'hi'));

        self::assertSame(['The connection "Main" has no address.', LlmFailure::Unconfigured], [$answer->error, $answer->failure]);
        $http->assertSentCount(0);
    }

    /** Before it is stored: the free question would let a wrong key in. */
    #[Test]
    public function each_model_of_a_connection_is_tried_before_it_is_kept(): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::OK), HttpResponse::make(401, ''));
        $resolver = new LlmProviderResolver();
        (new \ReflectionProperty($resolver, 'providers'))->setValue($resolver, LlmProviderRegistry::of(['openai_compatible' => $this->provider($http)]));

        self::assertEquals(new LlmConnectionRefusal('two', LlmFailure::Unauthorized), $resolver->check(new LlmConnection('c1', 'openai_compatible', 'Main', ['one', 'two', 'three'], 'https://ai.example/v1', 'another-made-up-key')));
        self::assertSame(
            array_map(static fn (string $model): string => 'POST https://ai.example/v1/chat/completions {"model":"' . $model . '","messages":[{"role":"user","content":"Answer with one word: OK"}]}', ['one', 'two']),
            array_map(static fn (HttpRequest $request): string => $request->method . ' ' . $request->url . ' ' . $request->body, $http->recorded()),
        );
    }

    /** Its key was given for the models it names. */
    #[Test]
    public function a_connection_is_asked_for_no_model_but_its_own(): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, self::OK));
        $connected = $this->provider($http)->withConnection(new LlmConnection('c1', 'openai_compatible', 'Main', ['one'], 'https://ai.example/v1', 'another-made-up-key'));

        self::assertSame([LlmFailure::Unconfigured, null], [$connected->trial('two'), $connected->trial('one')]);
        self::assertSame('{"model":"one","messages":[{"role":"user","content":"Answer with one word: OK"}]}', $http->recorded()[0]->body);
    }

    #[Test]
    public function another_model_is_asked_through_a_clone(): void
    {
        $provider = $this->provider(new FakeHttpClient());

        self::assertSame(['two', 'org/one', 'org/one'], [$provider->withModel(' two ')->model(), $provider->withModel(' ')->model(), $provider->model()]);
    }

    /** What a form for a connection is built from. */
    #[Test]
    public function its_address_and_model_are_the_owner_s_to_name_and_its_key_is_optional(): void
    {
        $type = OpenAiCompatibleProvider::type();

        self::assertSame(['openai_compatible', 'openai_compatible', '', '', false, true], [$this->provider(new FakeHttpClient())->name(), $type->name, $type->address, $type->model, $type->needsKey, $type->keyIsOptional]);
        self::assertSame([false, false, false], [GeminiProvider::type()->keyIsOptional, AnthropicProvider::type()->keyIsOptional, RemoteOllamaProvider::type()->keyIsOptional]);
        self::assertSame([true, true, false], [$type->takesKey(), GeminiProvider::type()->takesKey(), RemoteOllamaProvider::type()->takesKey()]);
        // Only the kinds without an address of their own show what one looks like.
        self::assertSame(
            ['https://ai.example.com/v1', 'http://192.168.1.10:11434', '', ''],
            [$type->addressExample, RemoteOllamaProvider::type()->addressExample, GeminiProvider::type()->addressExample, AnthropicProvider::type()->addressExample],
        );
    }

    /** @param list<array{name: string, description: string, parameters?: array<string, mixed>}> $tools */
    private function answerTo(int $status, string $body, array $tools = []): LlmResponse
    {
        return $this->provider((new FakeHttpClient())->queue(HttpResponse::make($status, $body)))->complete(new LlmRequest('', 'hi', tools: $tools));
    }

    /** @param array<string, mixed> $settings */
    private function provider(FakeHttpClient $http, array $settings = []): OpenAiCompatibleProvider
    {
        $provider = new OpenAiCompatibleProvider();
        foreach ($settings + ['http' => $http, 'baseUrl' => 'https://ai.test/v1/', 'apiKey' => 'made-up-key', 'model' => 'org/one', 'timeout' => 120, 'maxRetries' => 2, 'connectTimeout' => 5] as $name => $value) {
            (new \ReflectionProperty($provider, $name))->setValue($provider, $value);
        }

        return $provider;
    }
}
