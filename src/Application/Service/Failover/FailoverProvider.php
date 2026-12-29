<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Failover;

use Semitexa\Core\Lifecycle\WorkerDrainSignal;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/**
 * Several models as one: a call goes to the first that can take it, and
 * whatever that one fails — an outage, a refusal, credit run out — is asked
 * of the next. The answer says which model gave it (LlmResponse::$servedBy).
 *
 * A failure that will repeat whatever is asked (LlmFailure::isLasting(): no
 * key, a refused key, no credit, a daily quota) sets the model aside for
 * LLM_BENCH_SECONDS, in every worker (LlmProviderHealth): otherwise each
 * call would first wait for the same refusal. A model that does not answer
 * at all (a timeout, an unreachable host) is set aside for
 * LLM_BENCH_TRANSIENT_SECONDS, so the next calls do not each wait out the
 * same timeout. When every model is set aside they are asked anyway, in
 * order — set aside is a guess, silence is not an answer. So when those that
 * were ready have failed, the ones set aside for a refusal are asked last:
 * somebody may have paid meanwhile. One that did not answer is not waited for
 * again. A model that answers is set aside no longer.
 *
 * A request with tools goes only to models that take tools
 * (SupportsToolCallingInterface); the others would answer in text that the
 * caller reads as a tool call. When none of them does, all are asked.
 *
 * Made per use by LlmProviderResolver::route(), or by hand:
 * `new FailoverProvider([$claude, $gemini], $health, $logger)`.
 */
final class FailoverProvider implements LlmProviderInterface
{
    /** @var non-empty-list<LlmProviderInterface> */
    private readonly array $providers;

    /**
     * @param list<LlmProviderInterface> $providers in order of preference
     */
    public function __construct(
        array $providers,
        private readonly LlmProviderHealth $health,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?int $benchSeconds = null,
        /** A caller's own timeout: its timeout says nothing about the model, whose other callers may wait longer. */
        private readonly bool $callerTimeout = false,
    ) {
        if ($providers === []) {
            throw new \InvalidArgumentException('A FailoverProvider needs at least one provider.');
        }
        $this->providers = $providers;
    }

    /** @return non-empty-list<LlmProviderInterface> */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * Every model with these limits, where it takes them: the call that caps
     * a provider's timeout or tokens caps the whole chain. The retries go to
     * the last model only: the others give up at their first failure, so the
     * next one is asked at once (passed to all, a 529 was tried three times
     * before the reserve).
     */
    public function withLimits(int $timeoutSeconds, int $maxRetries, ?int $maxTokens = null, bool $thinking = true): self
    {
        $last = count($this->providers) - 1;
        $providers = [];
        foreach ($this->providers as $i => $provider) {
            $limited = method_exists($provider, 'withLimits')
                ? $provider->withLimits($timeoutSeconds, $i === $last ? $maxRetries : 0, $maxTokens, $thinking)
                : $provider;
            $providers[] = $limited instanceof LlmProviderInterface ? $limited : $provider;
        }

        return new self($providers, $this->health, $this->logger, $this->benchSeconds, callerTimeout: true);
    }

    /** The first choice on $model; the reserves keep their own (a model id names one vendor's model). */
    public function withModel(string $model): self
    {
        $first = $this->providers[0];
        if (!method_exists($first, 'withModel')) {
            return $this;
        }
        $switched = $first->withModel($model);
        if (!$switched instanceof LlmProviderInterface) {
            return $this;
        }
        $providers = $this->providers;
        $providers[0] = $switched;

        return new self($providers, $this->health, $this->logger, $this->benchSeconds, $this->callerTimeout);
    }

    /** The first choice's name: what is asked for. The answer says what answered. */
    public function name(): string
    {
        return $this->providers[0]->name();
    }

    public function baseUrl(): string
    {
        return $this->providers[0]->baseUrl();
    }

    public function model(): string
    {
        return $this->providers[0]->model();
    }

    /** Whether some model here takes native tools: a request with tools goes only to those. */
    public function supportsTools(): bool
    {
        foreach ($this->providers as $provider) {
            if ($provider instanceof SupportsToolCallingInterface) {
                return true;
            }
        }

        return false;
    }

    public function healthCheck(): bool
    {
        return $this->refusal() === null;
    }

    /**
     * Why none of the models here can be asked, as the first choice has it;
     * null when one can. A model that is set aside is asked after the others:
     * it may be one that lets every question about it wait for a timeout.
     */
    public function refusal(): ?LlmFailure
    {
        // Told apart once: a question takes seconds, and one that comes back meanwhile would be asked in neither half.
        $setAside = array_filter($this->providers, fn (LlmProviderInterface $p): bool => $this->health->isBenched(self::benchKey($p)));
        $refusals = [];
        foreach (array_diff_key($this->providers, $setAside) + $setAside as $i => $provider) {
            $refusals[$i] = match (true) {
                $provider instanceof SupportsConnectionsInterface => $provider->refusal(),
                $provider->healthCheck() => null,
                default => LlmFailure::Network,
            };
            if ($refusals[$i] === null) {
                return null;
            }
        }
        ksort($refusals);

        return array_values($refusals)[0] ?? null;
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        $tried = [];
        $reasons = [];
        $last = null;
        $failed = '';
        foreach ($this->order($request) as [$provider, $setAside, $again]) {
            $key = self::key($provider);
            try {
                $response = $provider->complete($request);
            } catch (\Throwable $e) {
                // A provider is to answer a failure, not throw one; one that
                // throws must not keep the reserves from being asked.
                $response = new LlmResponse(content: '', success: false, error: $e::class . ': ' . $e->getMessage(), latencyMs: 0, failure: LlmFailure::Malformed);
            }
            // A worker being drained cancels this coroutine's call, which
            // looks like no answer: that says nothing about the model, and
            // asking the next one would only be cancelled too. A real answer
            // (no credit, a 5xx) that came within the drain's grace period
            // is handled as always.
            if ($response->failure?->isUnreachable() === true && WorkerDrainSignal::isDraining()) {
                return $response->withServedBy($key);
            }
            if ($response->success) {
                if ($setAside) {
                    $this->health->reset(self::benchKey($provider));
                }
                if ($tried !== []) {
                    $this->logger?->info('llm.failover.served', ['by' => $key, 'after' => $tried]);
                }

                return $response->withServedBy($key);
            }

            $bench = match (true) {
                $response->failure?->isLasting() === true => $this->benchSeconds ?? LlmProviderHealth::benchSeconds(),
                // Under a caller's own short timeout a slow answer is that
                // caller's limit, not the model's: set aside for everyone,
                // a patient caller a moment later skipped a healthy model.
                $response->failure === LlmFailure::Timeout && $this->callerTimeout => 0,
                $response->failure?->isUnreachable() === true => LlmProviderHealth::transientBenchSeconds(),
                default => 0,
            };
            if ($bench > 0) {
                $this->health->bench(self::benchKey($provider), $bench, silent: $response->failure?->isUnreachable() === true);
            }
            $this->logger?->warning('llm.failover', [
                'from' => $key,
                'failure' => $response->failure?->value,
                'error' => mb_substr((string) $response->error, 0, 300),
                'benched_s' => $bench,
            ]);
            $tried[] = $key;
            $reasons[] = $key . ': ' . ($response->failure->value ?? 'failed');
            // One asked again refuses as it did before: whether to try once more is said by the last that was ready.
            if ($last === null || !$again) {
                $last = $response;
                $failed = $key;
            }
        }

        // order() is never empty, so the loop ran. The last failure, with
        // every model's reason: the first one's "no credit" is the news.
        return new LlmResponse(
            content: '',
            success: false,
            error: $last->error . (count($reasons) > 1 ? ' [' . implode('; ', $reasons) . ']' : ''),
            latencyMs: $last->latencyMs,
            failure: $last->failure,
            servedBy: $failed,
        );
    }

    /**
     * Who is asked, in turn, whether it is set aside, and whether it is asked only because the ready ones failed: those
     * that can take the request and are not set aside, then those set aside for a refusal; when every one is set aside,
     * all of them.
     *
     * @return non-empty-list<array{LlmProviderInterface, bool, bool}>
     */
    private function order(LlmRequest $request): array
    {
        $able = $this->providers;
        if ($request->tools !== []) {
            $withTools = array_values(array_filter($able, static fn (LlmProviderInterface $p): bool => $p instanceof SupportsToolCallingInterface));
            if ($withTools !== []) {
                $able = $withTools;
            }
        }
        // Told apart once: one set aside or let back meanwhile would be asked twice, or by nobody.
        $ready = $again = [];
        foreach ($able as $provider) {
            $key = self::benchKey($provider);
            if (!$this->health->isBenched($key)) {
                $ready[] = [$provider, false, false];
            } elseif (!$this->health->isSilent($key)) {
                $again[] = [$provider, true, true];
            }
        }

        return $ready !== [] ? [...$ready, ...$again] : array_map(static fn (LlmProviderInterface $p): array => [$p, true, false], $able);
    }

    /** What LlmResponse::$servedBy names: `<provider>:<model>`. */
    private static function key(LlmProviderInterface $provider): string
    {
        return $provider->name() . ':' . $provider->model();
    }

    /**
     * What is set aside: the model at its address. A local and a remote Ollama
     * both call themselves `ollama`, and one with no such model pulled must
     * not set the other aside. Through a stored connection, that connection's
     * model: one account out of credit says nothing of another's.
     */
    public static function benchKey(LlmProviderInterface $provider): string
    {
        $mark = $provider instanceof SupportsConnectionsInterface ? $provider->connectionMark() : '';

        return self::key($provider) . '@' . $provider->baseUrl() . ($mark === '' ? '' : '#' . $mark);
    }
}
