<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Http;

use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\RetryPolicy;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Llm\Domain\Enum\LlmFailure;

/**
 * The one HTTP exchange every provider makes, over the framework's client:
 * its retries (RetryPolicy: 429, 5xx, a connection that failed — 0.5 s, 1 s,
 * 1.5 s apart, Retry-After honoured up to 5 s), its timeouts, and a transport
 * failure as a status 0 with a failure kind. Each provider used to run its
 * own curl loop, each a little different.
 */
final class ProviderHttp
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: string, failure: ?LlmFailure}
     *         status 0 with `error` and `failure` set when no HTTP answer came
     */
    public static function post(HttpClientInterface $http, string $url, array $headers, string $payload, int $timeout, int $connectTimeout, int $retries): array
    {
        return self::send($http, 'POST', $url, $headers + ['Content-Type' => 'application/json'], $payload, $timeout, $connectTimeout, $retries);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: string, failure: ?LlmFailure}
     */
    public static function get(HttpClientInterface $http, string $url, array $headers, int $timeout, int $connectTimeout): array
    {
        return self::send($http, 'GET', $url, $headers, null, $timeout, $connectTimeout, 0);
    }

    /**
     * The cheap question, whether a provider is there and has a model: asked
     * once, and not waited for as an answer of a model is.
     *
     * @param array<string, string> $headers
     * @param string $field what the provider's own answer has: another server may answer 200 at that address too
     * @return array{failure: ?LlmFailure, answer: array<array-key, mixed>} failure null = yes, and $field is in the answer
     */
    public static function probe(HttpClientInterface $http, string $url, array $headers, string $field): array
    {
        $answer = self::get($http, $url, $headers, timeout: 5, connectTimeout: 3);
        if ($answer['status'] !== 200) {
            return ['failure' => $answer['failure'] ?? LlmFailure::fromHttp($answer['status'], '', $answer['body']), 'answer' => []];
        }
        $decoded = json_decode($answer['body'], true);

        return is_array($decoded) && isset($decoded[$field])
            ? ['failure' => null, 'answer' => $decoded]
            : ['failure' => LlmFailure::Malformed, 'answer' => []];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: string, failure: ?LlmFailure}
     */
    private static function send(HttpClientInterface $http, string $method, string $url, array $headers, ?string $payload, int $timeout, int $connectTimeout, int $retries): array
    {
        try {
            // A header value with a line break or NUL (a key read with a
            // trailing CR) is refused when the request is built: a failed
            // call, so a reserve can answer, not an exception out of complete().
            $request = new HttpRequest($method, $url, self::headers($headers), $payload ?? '');
        } catch (\InvalidArgumentException $e) {
            return ['status' => 0, 'body' => '', 'error' => $e->getMessage(), 'failure' => LlmFailure::Unconfigured];
        }
        try {
            $response = $http->send($request, new HttpCallOptions(
                // 0 used to mean "no limit" to curl; an hour is as good and keeps a bound.
                timeout: (float) ($timeout > 0 ? $timeout : 3600),
                connectTimeout: (float) max(1, $connectTimeout),
                retry: RetryPolicy::linear(max(0, $retries) + 1, 500, 5000)->allowingNonIdempotent(),
            ));
        } catch (HttpTransportException $e) {
            return ['status' => 0, 'body' => '', 'error' => $e->detail, 'failure' => LlmFailure::fromTransport($e->kind)];
        }

        return ['status' => $response->status, 'body' => self::withoutKey($response->body, $headers, $response->status === 200), 'error' => '', 'failure' => null];
    }

    /**
     * An answer is quoted in errors, in the log and the chat, and who gave it may have quoted the key in it. A short
     * key ("test", of a server at home) may be a word of a good answer, which is read and not quoted: it stays there.
     *
     * @param array<string, string> $headers
     */
    private static function withoutKey(string $body, array $headers, bool $good): string
    {
        foreach ($headers as $name => $value) {
            $key = (string) preg_replace('/^Bearer\s+/i', '', $value);
            if (preg_match('/key|authorization/i', $name) === 1 && (!$good || strlen($key) >= 8)) {
                $body = str_replace([$key, substr((string) json_encode($key), 1, -1)], '[key]', $body);
            }
        }

        return $body;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, list<string>>
     */
    private static function headers(array $headers): array
    {
        return array_map(static fn (string $value): array => [$value], $headers);
    }
}
