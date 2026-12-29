<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Http\Client\CurlHttpClient;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Llm\Application\Service\Connection\UsesConnection;
use Semitexa\Llm\Application\Service\Http\ChatTurns;
use Semitexa\Llm\Application\Service\Http\ProviderHttp;
use Semitexa\Llm\Application\Service\Http\ToolSchema;
use Semitexa\Llm\Attribute\AsLlmProvider;
use Semitexa\Llm\Domain\Contract\ListsModelsInterface;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\NamesMissingSettingsInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Contract\TriesModelsInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmModelList;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/**
 * Any service that speaks the Chat Completions API of OpenAI
 * (`{baseUrl}/chat/completions`): OpenRouter, Groq, Mistral, DeepSeek and more,
 * or a server of one's own (vLLM, LM Studio, llama.cpp, Ollama under `/v1`).
 * Which one, the address says; there is no address and no model by default. A
 * key goes along as `Authorization: Bearer` when there is one: a server of
 * one's own may ask for none.
 *
 * Only what all of them take is sent, so `withLimits(…, thinking: false)`
 * changes nothing here: how a model is told not to think differs from service
 * to service. A cap goes out as `max_tokens`, and thinking counts against it.
 * OpenAI itself is not one of them: its reasoning models refuse `max_tokens`.
 *
 * What comes back differs more. The text may be a list of parts, with the
 * model's thinking among them (Mistral); a tool's arguments a JSON string or
 * the map itself; an error may stand under `error`, at the root or in the
 * choice, and come with HTTP 200: a router has answered by the time the model
 * behind it fails (OpenRouter).
 */
#[AsLlmProvider('openai_compatible')]
final class OpenAiCompatibleProvider implements LlmProviderInterface, NamesMissingSettingsInterface, ListsModelsInterface, SupportsConnectionsInterface, SupportsToolCallingInterface, TriesModelsInterface
{
    use UsesConnection;

    /** What trial() asks a model, and how long it waits: a server of one's own may have to load it first. */
    private const QUESTION = 'Answer with one word: OK';
    private const QUESTION_SECONDS = 60;

    #[Config(env: 'OPENAI_COMPATIBLE_BASE_URL', default: '')]
    protected string $baseUrl;

    #[Config(env: 'OPENAI_COMPATIBLE_API_KEY', default: '')]
    protected string $apiKey;

    #[Config(env: 'OPENAI_COMPATIBLE_MODEL', default: '')]
    protected string $model;

    #[Config(env: 'OPENAI_COMPATIBLE_TIMEOUT', default: 120)]
    protected int $timeout;

    #[Config(env: 'OPENAI_COMPATIBLE_RETRIES', default: 2)]
    protected int $maxRetries;

    /** Connect phase only — see the note on {@see LocalOllamaProvider::$connectTimeout}. */
    #[Config(env: 'OPENAI_COMPATIBLE_CONNECT_TIMEOUT', default: 5)]
    protected int $connectTimeout;

    #[InjectAsReadonly]
    protected HttpClientInterface $http;

    /** A caller's cap for one kind of call; null = the service's own. Set on a clone alone. */
    protected ?int $maxTokens = null;

    public static function type(): LlmProviderType
    {
        return new LlmProviderType('openai_compatible', 'OpenAI-compatible', '', '', needsKey: false, keyIsOptional: true, addressExample: 'https://ai.example.com/v1');
    }

    public function name(): string
    {
        return 'openai_compatible';
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * Gives up after the first failure: a model with a reserve behind it hands
     * over at once instead of retrying (FailoverProvider, LlmProviderResolver::route()).
     */
    public function withoutRetries(): self
    {
        $c = clone $this;
        $c->maxRetries = 0;

        return $c;
    }

    /** A clone with a bounded per-call timeout, retry count and answer, for callers that must not hang on a slow model. */
    public function withLimits(int $timeoutSeconds, int $maxRetries, ?int $maxTokens = null, bool $thinking = true): self
    {
        $c = clone $this;
        $c->timeout = max(1, $timeoutSeconds);
        $c->maxRetries = $maxRetries;
        $c->maxTokens = $maxTokens !== null ? max(1, $maxTokens) : null;

        return $c;
    }

    /** A clone on another model of the same service, for a route or a decider that names one. */
    public function withModel(string $model): self
    {
        $model = trim($model);
        if ($model === '' || !$this->mayAsk($model)) {
            return $this;
        }
        $c = clone $this;
        $c->model = $model;

        return $c;
    }

    public function missingSettings(): array
    {
        return array_keys(array_map(trim(...), ['OPENAI_COMPATIBLE_BASE_URL' => $this->baseUrl, 'OPENAI_COMPATIBLE_MODEL' => $this->model]), '', true);
    }

    /**
     * What is free says little here: some services list their models to
     * anybody, whatever the key, some have no address to ask about one, or
     * fail there alone, and a key may be good for answers alone. So it is a
     * refusal when nothing is set or nobody answers. trial() says the rest,
     * and each question by its own answer: a service that is in trouble
     * everywhere fails there too.
     */
    public function refusal(?string $model = null): ?LlmFailure
    {
        if ($this->missing() !== '') {
            return LlmFailure::Unconfigured;
        }

        return ProviderHttp::get($this->http(), $this->url('/models/' . rawurlencode($model ?? $this->model)), $this->headers(), timeout: 5, connectTimeout: $this->connectTimeout)['failure'];
    }

    public function trial(string $model): ?LlmFailure
    {
        if (!$this->mayAsk($model)) {
            return LlmFailure::Unconfigured;
        }
        $asked = $this->withLimits(self::QUESTION_SECONDS, 0);
        $asked->model = $model;
        $failure = $asked->complete(new LlmRequest('', self::QUESTION))->failure;

        // Nothing in so plain a question can be wrong but the model: one that does not chat, or that the service names otherwise.
        return $failure === LlmFailure::BadRequest ? LlmFailure::Unconfigured : $failure;
    }

    public function models(): LlmModelList
    {
        return trim($this->baseUrl) === ''
            ? new LlmModelList([], LlmFailure::Unconfigured)
            : ProviderHttp::models($this->http(), $this->url('/models'), $this->headers(), 'data', $this->key(), static fn (array $one): array => [$one['id'] ?? null, $one['name'] ?? $one['display_name'] ?? null]);
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        return ProviderHttp::errorWithoutKey($this->answer($request), $this->key());
    }

    private function answer(LlmRequest $request): LlmResponse
    {
        if ($this->missing() !== '') {
            return LlmResponse::failed($this->missing(), LlmFailure::Unconfigured);
        }
        $payload = $this->encodeRequestBody($request);
        if ($payload === null) {
            return LlmResponse::failed('Failed to encode request: ' . json_last_error_msg(), LlmFailure::BadRequest);
        }

        $requestStart = hrtime(true);
        $answer = ProviderHttp::post($this->http(), $this->url('/chat/completions'), $this->headers(), $payload, timeout: $this->timeout, connectTimeout: $this->connectTimeout, retries: $this->maxRetries);
        $latencyMs = (hrtime(true) - $requestStart) / 1_000_000;

        return match (true) {
            $answer['status'] === 200 => $this->decodeResponse($answer['body'], $request->tools !== [], $latencyMs),
            $answer['failure'] !== null => LlmResponse::failed($answer['error'], $answer['failure'], $latencyMs),
            default => LlmResponse::failed("HTTP {$answer['status']}" . $this->said($answer['body']), self::kind($answer['status'], $answer['body'], $request->tools !== []), $latencyMs),
        };
    }

    /**
     * A router also answers 404 when nobody who serves the model fits the request (OpenRouter). With tools in the
     * request that says no more of the model than a 400 does, and it is not set aside for the requests without.
     */
    private static function kind(int $status, string $error, bool $hasTools): LlmFailure
    {
        return $status === 404 && $hasTools ? LlmFailure::BadRequest : LlmFailure::fromHttp($status, '', $error);
    }

    /** What has to be set before anybody can be asked; '' = nothing. */
    private function missing(): string
    {
        return match (true) {
            trim($this->baseUrl) === '' => $this->connection === null ? 'OPENAI_COMPATIBLE_BASE_URL is not set.' : 'The connection "' . $this->connection->name . '" has no address.',
            $this->model === '' => 'OPENAI_COMPATIBLE_MODEL is not set.',
            default => '',
        };
    }

    private function key(): string
    {
        return $this->keyOr($this->apiKey);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return $this->key() === '' ? [] : ['Authorization' => 'Bearer ' . $this->key()];
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/') . $path;
    }

    private function http(): HttpClientInterface
    {
        // Tests build a provider by hand; the container always injects it.
        return isset($this->http) ? $this->http : ($this->http = new CurlHttpClient());
    }

    /** The request body as JSON, or null when encoding fails. */
    private function encodeRequestBody(LlmRequest $request): ?string
    {
        $messages = ChatTurns::of($request);
        if ($request->systemPrompt !== '') {
            array_unshift($messages, ['role' => 'system', 'content' => $request->systemPrompt]);
        }
        $body = ['model' => $this->model, 'messages' => $messages];
        if ($request->tools !== []) {
            $body['tools'] = array_map(self::tool(...), $request->tools);
        }
        if ($this->maxTokens !== null) {
            $body['max_tokens'] = $this->maxTokens;
        }
        $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $payload === false ? null : $payload;
    }

    /**
     * @param array<array-key, mixed> $declaration
     * @return array{type: string, function: array{name: mixed, description: string, parameters: array<array-key, mixed>}}
     */
    private static function tool(array $declaration): array
    {
        ['name' => $name, 'description' => $description, 'schema' => $schema] = ToolSchema::of($declaration);

        return ['type' => 'function', 'function' => ['name' => $name, 'description' => $description, 'parameters' => $schema]];
    }

    private function decodeResponse(string $response, bool $hasTools, float $latencyMs): LlmResponse
    {
        $decoded = self::map(json_decode($response, true));
        $choice = self::firstChoice($decoded);
        $error = $decoded['error'] ?? $choice['error'] ?? null;
        if ($error !== null) {
            $code = self::map($error)['code'] ?? null;
            // The error alone tells the kind: what the model had written by then stands in the same answer.
            $alone = (string) json_encode(['error' => $error]);

            return LlmResponse::failed(
                'The service answered with an error' . $this->said($response),
                is_int($code) && $code >= 400 ? self::kind($code, $alone, $hasTools) : LlmFailure::Malformed,
                $latencyMs,
            );
        }
        $message = $choice['message'] ?? null;
        if (!is_array($message)) {
            return LlmResponse::failed('Invalid response structure: this is no answer of the OpenAI API', LlmFailure::Malformed, $latencyMs);
        }

        $ended = is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : 'unknown';
        $refusal = $message['refusal'] ?? null;
        if ($ended === 'content_filter' || (is_string($refusal) && $refusal !== '')) {
            return LlmResponse::failed('The model declined the request' . (is_string($refusal) && $refusal !== '' ? ': ' . $refusal : ' (content_filter)'), LlmFailure::Refused, $latencyMs);
        }

        $content = self::text($message['content'] ?? null);
        // First call wins — the planner acts on exactly one tool per turn. Nobody asked for one where no tools were sent.
        $call = $hasTools ? self::map(self::map(self::map($message['tool_calls'] ?? null)[0] ?? null)['function'] ?? null) : [];
        $toolCall = null;
        if (is_string($call['name'] ?? null)) {
            $arguments = self::arguments($call['arguments'] ?? '');
            if ($arguments === null) {
                return LlmResponse::failed("The model called {$call['name']} with arguments that cannot be read (finish_reason: {$ended})", LlmFailure::Malformed, $latencyMs);
            }
            $toolCall = ['name' => $call['name'], 'arguments' => $arguments];
        }
        if ($content === '' && $toolCall === null) {
            return LlmResponse::failed("The model gave no answer (finish_reason: {$ended})", LlmFailure::Malformed, $latencyMs);
        }

        $usage = self::map($decoded['usage'] ?? null);

        return new LlmResponse(
            content: $content,
            success: true,
            tokensUsed: self::count($usage, 'completion_tokens'),
            latencyMs: $latencyMs,
            toolCall: $toolCall,
            promptTokens: self::count($usage, 'prompt_tokens'),
            cachedTokens: self::count(self::map($usage['prompt_tokens_details'] ?? null), 'cached_tokens'),
        );
    }

    /** A string, or the text among the parts of a list: a model's thinking is another kind of part. */
    private static function text(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        $text = '';
        foreach (self::map($content) as $part) {
            $part = self::map($part);
            if (($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return $text;
    }

    /**
     * @return array<string, mixed>|null null = they are no map: a model writes the JSON itself, and can break off in it.
     */
    private static function arguments(mixed $arguments): ?array
    {
        if (is_string($arguments)) {
            // A tool that takes nothing is called with '' or 'null' by some.
            $arguments = in_array(trim($arguments), ['', 'null'], true) ? [] : json_decode($arguments, true);
        }
        /** @var array<string, mixed>|null */
        return is_array($arguments) && ($arguments === [] || !array_is_list($arguments)) ? $arguments : null;
    }

    /** `: <the service's own words>`, wherever it puts them, or the first 300 bytes of what it answered. */
    private function said(string $response): string
    {
        if ($response === '') {
            return '';
        }
        $decoded = self::map(json_decode($response, true));
        $error = $decoded['error'] ?? self::firstChoice($decoded)['error'] ?? $decoded;
        $words = is_array($error) ? $error['message'] ?? $error['detail'] ?? null : $error;

        return ': ' . (is_string($words) && $words !== '' ? $words : substr(ProviderHttp::withoutKey($response, $this->key()), 0, 300));
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @return array<array-key, mixed>
     */
    private static function firstChoice(array $decoded): array
    {
        return self::map(self::map($decoded['choices'] ?? null)[0] ?? null);
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @param array<array-key, mixed> $usage */
    private static function count(array $usage, string $key): ?int
    {
        return is_int($usage[$key] ?? null) ? $usage[$key] : null;
    }
}
