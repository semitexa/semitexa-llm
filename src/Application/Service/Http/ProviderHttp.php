<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Http;

use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\RetryPolicy;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmModelList;
use Semitexa\Llm\Domain\Model\LlmResponse;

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
     *         status 0 with `error` and `failure` set when no HTTP answer came; `body` is all that came, to be read:
     *         what is quoted of it goes through withoutKey()
     */
    public static function post(HttpClientInterface $http, string $url, #[\SensitiveParameter] array $headers, string $payload, int $timeout, int $connectTimeout, int $retries): array
    {
        return self::send($http, 'POST', $url, $headers + ['Content-Type' => 'application/json'], $payload, $timeout, $connectTimeout, $retries);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: string, failure: ?LlmFailure}
     */
    public static function get(HttpClientInterface $http, string $url, #[\SensitiveParameter] array $headers, int $timeout, int $connectTimeout): array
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
    public static function probe(HttpClientInterface $http, string $url, #[\SensitiveParameter] array $headers, string $field): array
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
     * The models a provider lists at $url, each once. What is no name of a model, or repeats the key, is left out: the
     * list is for a page, and whoever answers at an address of somebody's own may answer anything.
     *
     * @param array<string, string> $headers
     * @param string $list what the list is called in the answer; one that is nothing but a list is taken too
     * @param \Closure(array<array-key, mixed>): array{mixed, mixed} $read the name and the title of one of them
     */
    public static function models(HttpClientInterface $http, string $url, #[\SensitiveParameter] array $headers, string $list, #[\SensitiveParameter] string $key, \Closure $read): LlmModelList
    {
        $answer = self::get($http, $url, $headers, timeout: 15, connectTimeout: 5);
        if ($answer['status'] !== 200) {
            return new LlmModelList([], $answer['failure'] ?? LlmFailure::fromHttp($answer['status'], '', $answer['body']));
        }
        // Not as arrays: `{}`, which says nothing, would read as an empty list.
        $decoded = json_decode($answer['body']);
        $listed = is_object($decoded) ? $decoded->{$list} ?? null : $decoded;
        if (!is_array($listed)) {
            return new LlmModelList([], LlmFailure::Malformed);
        }
        $models = [];
        foreach ($listed as $one) {
            [$name, $title] = is_object($one) ? $read((array) $one) : [null, null];
            if (!is_string($name) || preg_match('/^[\x21-\x7E]{1,100}$/D', $name) !== 1 || self::withoutKey($name, $key) !== $name) {
                continue;
            }
            $title = is_string($title) && $title !== $name && mb_strlen($title) <= 100 && self::withoutKey($title, $key) === $title ? trim($title) : '';
            $models['=' . $name] ??= ['name' => $name, 'title' => $title];
        }

        return new LlmModelList(array_values($models));
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: string, failure: ?LlmFailure}
     */
    private static function send(HttpClientInterface $http, string $method, string $url, #[\SensitiveParameter] array $headers, ?string $payload, int $timeout, int $connectTimeout, int $retries): array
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

        return ['status' => $response->status, 'body' => $response->body, 'error' => '', 'failure' => null];
    }

    /**
     * Text of an answer as an error, the log or the chat may quote it: whoever gave the answer may have quoted the
     * key in it, whole or with its middle hidden. Only for what is shown, and before it is cut: what an answer says is
     * read from all of it, for a key may be a part of the very words it is read by.
     */
    public static function withoutKey(string $text, #[\SensitiveParameter] string $key): string
    {
        if ($key === '') {
            return $text;
        }
        // As JSON writes it first: a key that ends in a backslash is the beginning of its own JSON form.
        $written = array_unique([substr((string) json_encode($key), 1, -1), $key]);
        $text = str_replace($written, '[key]', $text);

        // Services name a key they refuse by its ends (sk-...wxyz, sk-ab****wxyz): these are a part of it all the same.
        // Every second part is what stands for the rest of it, also as JSON writes that, or words that say so ("ending in ...wxyz").
        $parts = preg_split('/(\*{2,}|\.{3,}|[xX]{4,}|(?:•|…|\\\\u202[26])++|(?:ending in|ends with|last \d+)(?:\\\\u202[26]|\W)++)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return '[not repeated: it could not be searched for the key]';
        }
        for ($at = 1; $at < count($parts); $at += 2) {
            [$before, $after, $head, $tail] = [$parts[$at - 1], $parts[$at + 1], 0, 0];
            foreach ($written as $form) {
                $head = max($head, self::overlap($before, $form));
                $tail = max($tail, self::overlap($form, $after));
            }
            if ($head + $tail > 0) {
                [$parts[$at - 1], $parts[$at], $parts[$at + 1]] = [substr($before, 0, strlen($before) - $head), '[key]', substr($after, $tail)];
            }
        }

        return implode('', $parts);
    }

    /**
     * How many letters at the end of the one are the first letters of the other. One alone fits too many words to say
     * anything. In steps of what is found, not of a letter: an answer can be a whole page with a thousand such places.
     */
    private static function overlap(#[\SensitiveParameter] string $one, #[\SensitiveParameter] string $other): int
    {
        $from = max(0, strlen($one) - strlen($other)) - 1;
        while (strlen($other) > 1 && ($from = strpos($one, substr($other, 0, 2), $from + 1)) !== false) {
            if (str_starts_with($other, substr($one, $from))) {
                return strlen($one) - $from;
            }
        }

        return 0;
    }

    /**
     * An answer as complete() gives it out. A failure may be told in words of the provider's, whatever the status
     * was: this is their one way out, so that no error has to think of the key. Only one that is cut short does,
     * before the cut. What a model said is given as it is.
     */
    public static function errorWithoutKey(LlmResponse $response, #[\SensitiveParameter] string $key): LlmResponse
    {
        return $response->success ? $response : new LlmResponse(
            content: '',
            success: false,
            error: self::withoutKey((string) $response->error, $key),
            latencyMs: $response->latencyMs,
            failure: $response->failure,
        );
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
