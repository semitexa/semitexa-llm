<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Semitexa\Cache\Domain\Contract\CacheManagerInterface;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Http\Client\CurlHttpClient;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Llm\Application\Service\Connection\UsesConnection;
use Semitexa\Llm\Application\Service\Http\ProviderHttp;
use Semitexa\Llm\Attribute\AsLlmProvider;
use Semitexa\Llm\Domain\Contract\ListsModelsInterface;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\NamesMissingSettingsInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmModelList;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/**
 * Google Gemini provider — talks to the Generative Language REST API
 * (`{baseUrl}/models/{model}:generateContent`), authenticating with the
 * `x-goog-api-key` header. Selected via `LLM_BACKEND=gemini`.
 *
 * The API key comes from Google AI Studio (https://aistudio.google.com/apikey),
 * NOT from a Google One subscription — the free tier is enough for development,
 * and pay-as-you-go billing (separate from Google One) lifts the rate limits.
 *
 * Gemini's wire shape differs from Ollama: the system prompt is a top-level
 * `systemInstruction`, turns live under `contents[]` with roles `user`/`model`
 * (there is no `assistant`/`system` turn role), and the answer is a concatenation
 * of `candidates[0].content.parts[].text`. This class is the only place that
 * knowledge lives — the rest of the module speaks `LlmRequest`/`LlmResponse`.
 *
 * CONTEXT CACHING. Two layers, both surfaced via `LlmResponse::$cachedTokens`:
 *
 * - Implicit (Google-side, free, on by default for Gemini 2.5+): requests whose
 *   token PREFIX matches a recent request get the cached part discounted. The
 *   provider can't opt in or out — what makes hits happen is callers keeping
 *   the prefix stable: static persona/rules first, volatile lines (dates, user
 *   profile) at the very end, history append-only. Minimum prompt size applies
 *   (2048 tokens on gemini-2.5-flash), so small prompts never hit it.
 *
 * - Explicit (`GEMINI_CONTEXT_CACHE=true`, off by default): the static prefix
 *   (systemInstruction + tools) is uploaded once as a `cachedContents` object
 *   with a TTL and referenced by name on every call, so its tokens are billed
 *   at the cached rate regardless of request timing. The cache object is
 *   immutable — per-conversation caching of growing history is deliberately
 *   NOT attempted (it would recreate the cache every turn and cost more in
 *   storage than it saves). Only prefixes at least
 *   GEMINI_CONTEXT_CACHE_MIN_CHARS long are cached: Gemini rejects caches
 *   below the model minimum (2048 tokens on 2.5 Flash), and tiny prefixes
 *   aren't worth a storage-billed object. Cache names are remembered per
 *   worker; expiry, deletion upstream, or refusal to cache all degrade
 *   gracefully to the uncached path.
 */
#[AsLlmProvider('gemini')]
#[SatisfiesServiceContract(of: LlmProviderInterface::class, factoryKey: LlmBackend::Gemini)]
final class GeminiProvider implements LlmProviderInterface, NamesMissingSettingsInterface, ListsModelsInterface, SupportsConnectionsInterface, SupportsToolCallingInterface
{
    use UsesConnection;

    #[Config(env: 'GEMINI_API_KEY', default: '')]
    protected string $apiKey;

    #[Config(env: 'GEMINI_BASE_URL', default: 'https://generativelanguage.googleapis.com/v1beta')]
    protected string $baseUrl;

    #[Config(env: 'GEMINI_MODEL', default: 'gemini-2.5-flash')]
    protected string $model;

    #[Config(env: 'GEMINI_TIMEOUT', default: 120)]
    protected int $timeout;

    #[Config(env: 'GEMINI_RETRIES', default: 2)]
    protected int $maxRetries;

    #[InjectAsReadonly]
    protected HttpClientInterface $http;

    /**
     * Connect phase only — see the note on {@see LocalOllamaProvider::$connectTimeout}.
     * A generous generation budget must not also become the price of an endpoint that
     * has gone away and never answers the handshake.
     */
    #[Config(env: 'GEMINI_CONNECT_TIMEOUT', default: 5)]
    protected int $connectTimeout;

    #[Config(env: 'GEMINI_CONTEXT_CACHE', default: false)]
    protected bool $contextCache;

    #[Config(env: 'GEMINI_CONTEXT_CACHE_TTL', default: 3600)]
    protected int $contextCacheTtl;

    /**
     * Prefixes shorter than this many characters are never cached explicitly.
     * Cyrillic runs ~2 chars/token, English ~4, so the 6000 default clears the
     * 2048-token model minimum for the mixed prompts Solomiia-style assistants
     * send, without attempting doomed cache creates for small prompts.
     */
    #[Config(env: 'GEMINI_CONTEXT_CACHE_MIN_CHARS', default: 6000)]
    protected int $contextCacheMinChars;

    /**
     * Clone-only tuning (never injected). null $maxTokens = no `maxOutputTokens`
     * cap; $thinking = false sends `thinkingConfig.thinkingBudget = 0` so a
     * thinking-capable model (e.g. gemini-2.5-flash) spends its output budget on
     * the answer, not on a reasoning trace we don't consume.
     */
    protected ?int $maxTokens = null;
    protected bool $thinking = true;

    /**
     * Shared registry of live explicit caches (L2), so every Swoole worker AND
     * every restart reuses ONE `cachedContents` object per prefix instead of
     * minting its own — the worker-local static below is only an L1 in front of
     * it. Without this, a multi-worker server piles up dozens of duplicate caches
     * (paying creation + storage) that each serve a handful of requests, so the
     * discount never outruns the overhead. Optional: unset off-container (tests),
     * where it degrades to L1-only.
     */
    #[InjectAsReadonly]
    protected CacheManagerInterface $cache;

    /**
     * Worker-local L1 registry: prefix fingerprint → `cachedContents/...` name +
     * unix expiry. Static so every clone and request the worker serves skips the
     * L2 round-trip once warm.
     *
     * @var array<string, array{name: string, expiresAt: int}>
     */
    private static array $cachedPrefixes = [];

    /**
     * Prefix fingerprints Gemini refused to cache (e.g. below the model's token
     * minimum) → unix time until which we won't retry creating them. Prevents a
     * failed create from being re-attempted on every single completion.
     *
     * @var array<string, int>
     */
    private static array $cacheRefusals = [];

    private const CACHE_REFUSAL_BACKOFF_S = 600;

    /** Reuse a cache only while it has at least this long left to live. */
    private const CACHE_EXPIRY_MARGIN_S = 30;

    public static function type(): LlmProviderType
    {
        return new LlmProviderType('gemini', 'Google Gemini', 'https://generativelanguage.googleapis.com/v1beta', 'gemini-2.5-flash', needsKey: true);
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

    public function name(): string
    {
        return 'gemini';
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
     * A clone with a bounded per-call timeout + retry count (and, optionally, a
     * `maxOutputTokens` cap and thinking toggle) — mirrors the Ollama providers so
     * callers that must not hang on a slow model (e.g. the skin seed picker) get
     * the same seam regardless of the active backend.
     */
    public function withLimits(int $timeoutSeconds, int $maxRetries, ?int $maxTokens = null, bool $thinking = true): self
    {
        $c = clone $this;
        $c->timeout = max(1, $timeoutSeconds);
        $c->maxRetries = max(0, $maxRetries);
        $c->maxTokens = $maxTokens !== null ? max(1, $maxTokens) : null;
        $c->thinking = $thinking;

        return $c;
    }

    /**
     * A clone that talks to a DIFFERENT Gemini model — the seam for two-tier
     * routing (RFC-002 §4.1): a cheap/fast model (e.g. gemini-2.5-flash-lite)
     * for silent classification/tool-picking, the strong model for the reply.
     * Everything else (key, base URL, caching) is inherited; the context cache
     * keys on the model, so each tier gets its own cache. A blank model is a
     * no-op, so callers can pass an unset config safely.
     */
    public function withModel(string $model): self
    {
        $model = trim($model);
        if ($model === '' || $model === $this->model || !$this->mayAsk($model)) {
            return $this;
        }
        $c = clone $this;
        $c->model = $model;

        return $c;
    }

    public function missingSettings(): array
    {
        return array_keys(array_map(trim(...), ['GEMINI_API_KEY' => $this->apiKey, 'GEMINI_BASE_URL' => $this->baseUrl, 'GEMINI_MODEL' => $this->model]), '', true);
    }

    public function refusal(?string $model = null): ?LlmFailure
    {
        if ($this->key() === '') {
            return LlmFailure::Unconfigured;
        }

        return ProviderHttp::probe($this->http(), $this->baseUrl . '/models/' . rawurlencode($model ?? $this->model), $this->headers(), 'name')['failure'];
    }

    public function models(): LlmModelList
    {
        if ($this->key() === '') {
            return new LlmModelList([], LlmFailure::Unconfigured);
        }

        return ProviderHttp::models($this->http(), $this->baseUrl . '/models?pageSize=1000', $this->headers(), 'models', $this->key(), static fn (array $one): array => [
            // One that only makes vectors or pictures is asked by another method.
            in_array('generateContent', (array) ($one['supportedGenerationMethods'] ?? ['generateContent']), true) && is_string($one['name'] ?? null) ? preg_replace('~^models/~', '', $one['name']) : null,
            $one['displayName'] ?? null,
        ]);
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        return ProviderHttp::errorWithoutKey($this->answer($request), $this->key());
    }

    private function answer(LlmRequest $request): LlmResponse
    {
        if ($this->key() === '') {
            return new LlmResponse(
                content: '',
                success: false,
                error: $this->keyIsMissing('GEMINI_API_KEY'),
                failure: LlmFailure::Unconfigured,
                latencyMs: 0,
            );
        }

        // Explicit context caching: reference the (already or freshly) uploaded
        // static prefix instead of resending it. Any failure along the way simply
        // leaves $cachedContent null and the request goes out self-contained.
        $fingerprint = null;
        $cachedContent = null;
        if ($this->contextCache && $request->systemPrompt !== '' && $this->prefixSize($request) >= $this->contextCacheMinChars) {
            $fingerprint = $this->prefixFingerprint($request);
            $cachedContent = $this->ensureCachedPrefix($fingerprint, $request);
        }

        $payload = $this->encodeRequestBody($request, $cachedContent);

        if ($payload === null) {
            return new LlmResponse(
                content: '',
                success: false,
                error: 'Failed to encode request: ' . json_last_error_msg(),
                failure: LlmFailure::BadRequest,
                latencyMs: 0,
            );
        }

        $url = $this->baseUrl . '/models/' . rawurlencode($this->model) . ':generateContent';

        // 429 and 5xx are retried (ProviderHttp); 4xx auth and quota errors are not.
        $requestStart = hrtime(true);
        $answer = ProviderHttp::post($this->http(), $url, $this->headers(), $payload, timeout: $this->timeout, connectTimeout: $this->connectTimeout, retries: $this->maxRetries);

        // A 404, or a 400/403 naming the cache, while referencing one means
        // the cachedContents object expired or was deleted upstream — drop it
        // and replay the same request self-contained, once. The next
        // completion will recreate the cache. Any other 4xx is about the
        // request: replayed, it failed twice and dropped a good cache.
        if ($cachedContent !== null && $fingerprint !== null && self::cacheIsGone($answer['status'], $answer['body'])) {
            unset(self::$cachedPrefixes[$fingerprint]);
            $this->sharedCacheForget($fingerprint);
            $retryPayload = $this->encodeRequestBody($request, null);
            if ($retryPayload !== null) {
                $answer = ProviderHttp::post($this->http(), $url, $this->headers(), $retryPayload, timeout: $this->timeout, connectTimeout: $this->connectTimeout, retries: $this->maxRetries);
            }
        }

        $latencyMs = (hrtime(true) - $requestStart) / 1_000_000;
        $response = $answer['body'];

        if ($answer['status'] !== 200) {
            $detail = $response !== '' ? ': ' . substr(ProviderHttp::withoutKey($response, $this->key()), 0, 300) : '';

            return new LlmResponse(
                content: '',
                success: false,
                error: $answer['error'] !== '' ? $answer['error'] : "HTTP {$answer['status']}{$detail}",
                failure: $answer['failure'] ?? LlmFailure::fromHttp($answer['status'], '', $response),
                latencyMs: $latencyMs,
            );
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            return new LlmResponse(
                content: '',
                success: false,
                error: 'Invalid response structure from Gemini',
                failure: LlmFailure::Malformed,
                latencyMs: $latencyMs,
            );
        }

        // A prompt blocked before generation carries no candidates, only feedback.
        if (isset($decoded['promptFeedback']['blockReason'])) {
            return new LlmResponse(
                content: '',
                success: false,
                error: 'Prompt blocked by Gemini: ' . (string) $decoded['promptFeedback']['blockReason'],
                failure: LlmFailure::Refused,
                latencyMs: $latencyMs,
            );
        }

        $parts = $decoded['candidates'][0]['content']['parts'] ?? null;
        if (!is_array($parts)) {
            $finishReason = $decoded['candidates'][0]['finishReason'] ?? 'unknown';
            return new LlmResponse(
                content: '',
                success: false,
                error: 'Gemini returned no content (finishReason: ' . (string) $finishReason . ')',
                failure: in_array($finishReason, ['SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII'], true) ? LlmFailure::Refused : LlmFailure::Malformed,
                latencyMs: $latencyMs,
            );
        }

        $content = '';
        $toolCall = null;
        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $content .= $part['text'];
            }
            // Gemini names the call `functionCall` and its arguments `args`; we
            // normalise to the provider-agnostic {name, arguments} shape. First
            // call wins — the planner acts on exactly one tool per turn.
            if ($toolCall === null
                && isset($part['functionCall']['name'])
                && is_string($part['functionCall']['name'])
            ) {
                $args = $part['functionCall']['args'] ?? [];
                $toolCall = [
                    'name' => $part['functionCall']['name'],
                    'arguments' => is_array($args) ? $args : [],
                ];
            }
        }

        // Full usage picture: output tokens (tokensUsed, as before), input tokens,
        // and how many input tokens the context cache served — the field to watch
        // when verifying that prompts are actually cache-friendly.
        $usage = is_array($decoded['usageMetadata'] ?? null) ? $decoded['usageMetadata'] : [];
        $tokensUsed = isset($usage['candidatesTokenCount']) ? (int) $usage['candidatesTokenCount'] : null;
        $promptTokens = isset($usage['promptTokenCount']) ? (int) $usage['promptTokenCount'] : null;
        $cachedTokens = isset($usage['cachedContentTokenCount']) ? (int) $usage['cachedContentTokenCount'] : null;

        return new LlmResponse(
            content: $content,
            success: true,
            tokensUsed: $tokensUsed,
            latencyMs: $latencyMs,
            toolCall: $toolCall,
            promptTokens: $promptTokens,
            cachedTokens: $cachedTokens,
        );
    }

    /**
     * The request body as JSON, or null when encoding fails. With a cache name,
     * `cachedContent` replaces `systemInstruction` + `tools` — Gemini rejects a
     * request that carries both the cache reference and the fields it contains.
     */
    private function encodeRequestBody(LlmRequest $request, ?string $cachedContent): ?string
    {
        $contents = [];

        foreach ($request->history as $entry) {
            $role = ($entry['role'] === 'assistant' || $entry['role'] === 'model') ? 'model' : 'user';
            $contents[] = ['role' => $role, 'parts' => [['text' => $entry['content']]]];
        }

        $contents[] = ['role' => 'user', 'parts' => [['text' => $request->userMessage]]];

        $body = ['contents' => $contents];

        if ($cachedContent !== null) {
            $body['cachedContent'] = $cachedContent;
        } else {
            if ($request->systemPrompt !== '') {
                $body['systemInstruction'] = ['parts' => [['text' => $request->systemPrompt]]];
            }

            // Native function-calling: expose the caller's tools so the model returns a
            // structured `functionCall` (name + typed args) instead of JSON-in-text we
            // would have to parse and salvage. Only set when tools are supplied, so the
            // plain completion path is byte-identical to before.
            if ($request->tools !== []) {
                $body['tools'] = [['functionDeclarations' => $request->tools]];
            }
        }

        $generationConfig = [];
        if ($this->maxTokens !== null) {
            $generationConfig['maxOutputTokens'] = $this->maxTokens;
        }
        if (!$this->thinking) {
            // Only sent when explicitly disabled — a thinking-capable model would
            // otherwise spend part of its output budget on the reasoning trace.
            $generationConfig['thinkingConfig'] = ['thinkingBudget' => 0];
        }
        if ($generationConfig !== []) {
            $body['generationConfig'] = $generationConfig;
        }

        $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return $payload === false ? null : $payload;
    }

    /** Rough size of the cacheable prefix (system prompt + tool declarations). */
    private function prefixSize(LlmRequest $request): int
    {
        $toolsJson = $request->tools !== [] ? (string) json_encode($request->tools, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : '';

        return strlen($request->systemPrompt) + strlen($toolsJson);
    }

    /** Identity of the cacheable prefix: same model + system + tools ⇒ same cache, within one connection: a cache belongs to the account whose key made it. */
    private function prefixFingerprint(LlmRequest $request): string
    {
        $toolsJson = $request->tools !== [] ? (string) json_encode($request->tools, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : '';

        return sha1(($this->connection === null ? '' : $this->connectionMark() . '|') . $this->model . '|' . $this->contextCacheTtl . '|' . $request->systemPrompt . '|' . $toolsJson);
    }

    /**
     * The live `cachedContents/...` name for this prefix — reused while valid,
     * created via the API when absent, null when Gemini can't or won't cache it
     * (below the model's token minimum, quota, transient failure). A refusal is
     * remembered for a while so we don't pay a failed create per completion.
     */
    private function ensureCachedPrefix(string $fingerprint, LlmRequest $request): ?string
    {
        $now = time();

        // L1 (worker-local): fastest, skips the shared round-trip once warm.
        $entry = self::$cachedPrefixes[$fingerprint] ?? null;
        if ($entry !== null && $entry['expiresAt'] - self::CACHE_EXPIRY_MARGIN_S > $now) {
            return $entry['name'];
        }
        unset(self::$cachedPrefixes[$fingerprint]);

        // L2 (shared): another worker or a previous boot already created it.
        $shared = $this->sharedCacheGet($fingerprint);
        if ($shared !== null && $shared['expiresAt'] - self::CACHE_EXPIRY_MARGIN_S > $now) {
            self::$cachedPrefixes[$fingerprint] = $shared;

            return $shared['name'];
        }

        if ((self::$cacheRefusals[$fingerprint] ?? 0) > $now) {
            return null;
        }

        $body = [
            'model' => 'models/' . $this->model,
            'systemInstruction' => ['parts' => [['text' => $request->systemPrompt]]],
            'ttl' => $this->contextCacheTtl . 's',
        ];
        if ($request->tools !== []) {
            $body['tools'] = [['functionDeclarations' => $request->tools]];
        }

        $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($payload === false) {
            self::$cacheRefusals[$fingerprint] = $now + self::CACHE_REFUSAL_BACKOFF_S;

            return null;
        }

        // One attempt: a cache that cannot be made is only a missed saving.
        $answer = ProviderHttp::post($this->http(), $this->baseUrl . '/cachedContents', $this->headers(), $payload, timeout: min($this->timeout, 20), connectTimeout: $this->connectTimeout, retries: 0);

        $decoded = $answer['status'] === 200 ? json_decode($answer['body'], true) : null;
        $name = is_array($decoded) && isset($decoded['name']) && is_string($decoded['name']) ? $decoded['name'] : null;

        // Kept where every worker reads it, and long after the connection has another key: not with the key in it.
        if ($name === null || ProviderHttp::withoutKey($name, $this->key()) !== $name) {
            self::$cacheRefusals[$fingerprint] = $now + self::CACHE_REFUSAL_BACKOFF_S;

            return null;
        }

        unset(self::$cacheRefusals[$fingerprint]);
        $stored = ['name' => $name, 'expiresAt' => $now + $this->contextCacheTtl];
        self::$cachedPrefixes[$fingerprint] = $stored;
        $this->sharedCachePut($fingerprint, $stored);

        return $name;
    }

    private function sharedCacheKey(string $fingerprint): string
    {
        return 'gemini:ctxcache:' . $fingerprint;
    }

    /** @return array{name: string, expiresAt: int}|null */
    private function sharedCacheGet(string $fingerprint): ?array
    {
        if (!isset($this->cache)) {
            return null;
        }
        $v = $this->cache->get($this->sharedCacheKey($fingerprint));

        return is_array($v) && isset($v['name'], $v['expiresAt']) && is_string($v['name'])
            ? ['name' => $v['name'], 'expiresAt' => (int) $v['expiresAt']]
            : null;
    }

    /** @param array{name: string, expiresAt: int} $entry */
    private function sharedCachePut(string $fingerprint, array $entry): void
    {
        if (isset($this->cache)) {
            $this->cache->put($this->sharedCacheKey($fingerprint), $entry, $this->contextCacheTtl);
        }
    }

    private function sharedCacheForget(string $fingerprint): void
    {
        if (isset($this->cache)) {
            $this->cache->forget($this->sharedCacheKey($fingerprint));
        }
    }

    private function key(): string
    {
        return $this->keyOr($this->apiKey);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['x-goog-api-key' => $this->key()];
    }

    private function http(): HttpClientInterface
    {
        // Tests build a provider by hand; the container always injects it.
        return isset($this->http) ? $this->http : ($this->http = new CurlHttpClient());
    }

    private static function cacheIsGone(int $status, string $body): bool
    {
        // "CachedContent not found", "Cache content 123 is expired".
        return $status === 404 || (in_array($status, [400, 403], true) && preg_match('/cache[d\s]*content/i', $body) === 1);
    }
}
