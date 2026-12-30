<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Failover;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Llm\Application\Service\Failover\FailoverProvider;
use Semitexa\Llm\Application\Service\Failover\LlmProviderHealth;
use Semitexa\Llm\Application\Service\ScriptedProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/**
 * Several models as one, the reserves asked when the first fails — made for a
 * guest chat that must never go silent (apartments), kept general: any number
 * of models, a failure kind rather than error text, and models set aside in
 * every worker rather than in the one that saw the refusal.
 */
final class FailoverProviderTest extends TestCase
{
    private LlmProviderHealth $health;

    protected function setUp(): void
    {
        $this->health = new LlmProviderHealth();
    }

    #[Test]
    public function the_first_model_answers_when_it_can(): void
    {
        $claude = new ScriptedProvider(['from claude'], 'anthropic', 'claude-opus-5-5');
        $gemini = new ScriptedProvider(['from gemini'], 'gemini', 'gemini-3.8-flash');

        $response = $this->chain($claude, $gemini)->complete(self::request());

        self::assertSame('from claude', $response->content);
        self::assertSame('anthropic:claude-opus-5-5', $response->servedBy);
        self::assertSame([], $gemini->requests, 'the reserve is not asked');
    }

    #[Test]
    public function each_reserve_is_asked_in_turn_until_one_answers(): void
    {
        $claude = new ScriptedProvider([LlmResponse::failed('HTTP 503', LlmFailure::ServerError)], 'anthropic', 'opus');
        $gemini = new ScriptedProvider([LlmResponse::failed('timed out', LlmFailure::Timeout)], 'gemini', 'flash');
        $local = new ScriptedProvider(['from ollama'], 'local', 'gemma');

        $response = $this->chain($claude, $gemini, $local)->complete(self::request());

        self::assertTrue($response->success);
        self::assertSame('local:gemma', $response->servedBy);
        self::assertFalse($this->health->isBenched('anthropic:opus@'), 'a 503 may pass next time: not set aside');
    }

    #[Test]
    public function a_model_out_of_credit_is_set_aside_and_not_asked_again(): void
    {
        $claude = new ScriptedProvider([LlmResponse::failed('HTTP 400: credit balance is too low', LlmFailure::NoCredit), 'never'], 'anthropic', 'opus');
        $gemini = new ScriptedProvider(['one', 'two'], 'gemini', 'flash');
        $chain = $this->chain($claude, $gemini);

        self::assertSame('one', $chain->complete(self::request())->content);
        self::assertSame('two', $chain->complete(self::request())->content);
        self::assertCount(1, $claude->requests, 'set aside after the first refusal');
        self::assertTrue($this->health->isBenched(FailoverProvider::benchKey($claude)));

        $this->health->reset();
        self::assertSame('never', $chain->complete(self::request())->content, 'asked again once reset');
    }

    #[Test]
    public function every_model_set_aside_means_all_are_asked_anyway(): void
    {
        $claude = new ScriptedProvider(['claude is back'], 'anthropic', 'opus');
        $gemini = new ScriptedProvider([], 'gemini', 'flash');
        $this->health->bench(FailoverProvider::benchKey($claude), 300);
        $this->health->bench(FailoverProvider::benchKey($gemini), 300);

        $response = $this->chain($claude, $gemini)->complete(self::request());

        self::assertSame('claude is back', $response->content, 'set aside is a guess; silence is not an answer');
    }

    /** The reserve's outage was the whole answer, though the first one's owner may have paid meanwhile. */
    #[Test]
    public function one_set_aside_is_asked_last_when_the_ready_ones_failed(): void
    {
        $claude = new ScriptedProvider(['paid meanwhile', 'and it is first again'], 'anthropic', 'opus');
        $gemini = new ScriptedProvider([LlmResponse::failed('HTTP 503', LlmFailure::ServerError)], 'gemini', 'flash');
        $local = new ScriptedProvider([LlmResponse::failed('HTTP 500', LlmFailure::ServerError)], 'local', 'gemma');
        $this->health->bench(FailoverProvider::benchKey($claude), 300);
        $chain = $this->chain($claude, $gemini, $local);

        $response = $chain->complete(self::request());

        self::assertSame(['paid meanwhile', 'anthropic:opus'], [$response->content, $response->servedBy]);
        self::assertCount(1, $local->requests, 'after every ready one');
        self::assertSame('and it is first again', $chain->complete(self::request())->content, 'one that answers is set aside no longer');
        self::assertCount(1, $gemini->requests);
    }

    #[Test]
    public function one_set_aside_is_not_asked_while_a_ready_one_answers(): void
    {
        $claude = new ScriptedProvider(['never'], 'anthropic', 'opus');
        $this->health->bench(FailoverProvider::benchKey($claude), 300);

        self::assertSame('from gemini', $this->chain($claude, new ScriptedProvider(['from gemini'], 'gemini', 'flash'))->complete(self::request())->content);
        self::assertSame([], $claude->requests);
        self::assertTrue($this->health->isBenched(FailoverProvider::benchKey($claude)));
    }

    /** Whoever asks has waited for the reserve already; the time that one took to say nothing would come on top. */
    #[Test]
    public function one_that_gave_no_answer_is_not_waited_for_again(): void
    {
        $claude = new ScriptedProvider([LlmResponse::failed('timed out', LlmFailure::Timeout), 'never'], 'anthropic', 'opus');
        $gemini = new ScriptedProvider(['one', LlmResponse::failed('HTTP 503', LlmFailure::ServerError)], 'gemini', 'flash');
        $chain = $this->chain($claude, $gemini);

        self::assertSame('one', $chain->complete(self::request())->content);
        $response = $chain->complete(self::request());

        self::assertSame(LlmFailure::ServerError, $response->failure);
        self::assertCount(1, $claude->requests);
    }

    /** Its "no credit" is known; a reserve's outage passes, and that is what a caller goes by. */
    #[Test]
    public function one_that_refuses_again_does_not_hide_why_the_ready_one_failed(): void
    {
        $noCredit = LlmResponse::failed('HTTP 402', LlmFailure::NoCredit);
        $claude = new ScriptedProvider([$noCredit, $noCredit], 'anthropic', 'opus');
        $gemini = new ScriptedProvider(['one', LlmResponse::failed('HTTP 503', LlmFailure::ServerError)], 'gemini', 'flash');
        $chain = $this->chain($claude, $gemini);

        $chain->complete(self::request());
        $response = $chain->complete(self::request());

        self::assertSame([LlmFailure::ServerError, 'gemini:flash'], [$response->failure, $response->servedBy]);
        self::assertStringContainsString('gemini:flash: server_error; anthropic:opus: no_credit', (string) $response->error);
        self::assertTrue($this->health->isBenched(FailoverProvider::benchKey($claude)));
    }

    #[Test]
    public function a_request_with_tools_goes_only_to_models_that_take_tools(): void
    {
        $textOnly = new TextOnlyProvider();
        $gemini = new ScriptedProvider([new LlmResponse('', true, toolCall: ['name' => 'book', 'arguments' => []])], 'gemini', 'flash');

        $response = $this->chain($textOnly, $gemini)->complete(new LlmRequest('s', 'u', tools: [['name' => 'book', 'description' => 'd', 'parameters' => []]]));

        self::assertSame('book', $response->toolCall['name'] ?? null);
        self::assertSame(0, $textOnly->calls, 'it would have answered in text the caller reads as a tool call');
        self::assertSame('ok', $this->chain($textOnly, $gemini)->complete(self::request())->content, 'without tools it is first again');
    }

    #[Test]
    public function when_all_fail_the_last_failure_comes_back_named(): void
    {
        $response = $this->chain(
            new ScriptedProvider([LlmResponse::failed('a', LlmFailure::ServerError)], 'anthropic', 'opus'),
            new ScriptedProvider([LlmResponse::failed('b', LlmFailure::RateLimited)], 'gemini', 'flash'),
        )->complete(self::request());

        self::assertFalse($response->success);
        self::assertSame(LlmFailure::RateLimited, $response->failure);
        self::assertSame('gemini:flash', $response->servedBy);
    }

    #[Test]
    public function it_names_what_was_asked_for_not_what_answered(): void
    {
        $chain = $this->chain(new ScriptedProvider([], 'anthropic', 'opus'), new ScriptedProvider([], 'gemini', 'flash'));

        self::assertSame(['anthropic', 'opus'], [$chain->name(), $chain->model()]);
        self::assertTrue($chain->supportsTools());
    }

    /** A hung endpoint: each call would wait out its timeout before the reserve. */
    #[Test]
    public function a_model_that_does_not_answer_is_set_aside_briefly(): void
    {
        $claude = new ScriptedProvider([LlmResponse::failed('Operation timed out', LlmFailure::Timeout)], 'anthropic', 'opus');
        $gemini = new ScriptedProvider(['one', 'two'], 'gemini', 'flash');
        $chain = $this->chain($claude, $gemini);

        $chain->complete(self::request());
        $chain->complete(self::request());

        self::assertCount(1, $claude->requests, 'not asked again while set aside');
    }

    #[Test]
    public function the_last_failure_carries_every_model_s_reason(): void
    {
        $response = $this->chain(
            new ScriptedProvider([LlmResponse::failed('HTTP 400', LlmFailure::NoCredit)], 'anthropic', 'opus'),
            new ScriptedProvider([LlmResponse::failed('HTTP 503', LlmFailure::ServerError)], 'gemini', 'flash'),
        )->complete(self::request());

        self::assertStringContainsString('anthropic:opus: no_credit', (string) $response->error, 'the first one\'s "no credit" is the news');
        self::assertSame(LlmFailure::ServerError, $response->failure);
    }

    #[Test]
    public function limits_and_a_model_reach_the_members_that_take_them(): void
    {
        $chain = $this->chain(new ScriptedProvider([], 'anthropic', 'opus'), new TextOnlyProvider())->withModel('haiku');

        self::assertSame(['opus', 'gemma'], array_map(static fn ($p) => $p->model(), $chain->providers()), 'ScriptedProvider cannot switch: kept');

        $text = new TextOnlyProvider();
        [$limited, $untouched] = $this->chain(new LimitedProvider('anthropic'), $text)->withLimits(10, 1, 100, false)->providers();
        self::assertInstanceOf(LimitedProvider::class, $limited);
        self::assertSame([10, 0, 100, false], [$limited->timeout, $limited->retries, $limited->maxTokens, $limited->thinking], 'a reserve stands behind it: no retries');
        self::assertSame($text, $untouched, 'a member without withLimits() is passed through as it is');
    }

    /** Passed to every member, a 529 was tried three times before the reserve was asked. */
    #[Test]
    public function a_caller_s_retries_go_to_the_last_model_only(): void
    {
        $chain = $this->chain(new LimitedProvider('anthropic'), new LimitedProvider('gemini'), new LimitedProvider('local'))->withLimits(30, 2);

        self::assertSame([0, 0, 2], array_map(static fn (LlmProviderInterface $p): ?int => $p instanceof LimitedProvider ? $p->retries : null, $chain->providers()));
    }

    /** A caller's three-second budget set a healthy model aside for the patient caller a moment later. */
    #[Test]
    public function a_timeout_under_a_caller_s_own_limit_sets_nothing_aside(): void
    {
        $claude = new ScriptedProvider([LlmResponse::failed('Operation timed out', LlmFailure::Timeout), 'from claude'], 'anthropic', 'opus');
        $gemini = new ScriptedProvider(['from gemini'], 'gemini', 'flash');
        $chain = $this->chain($claude, $gemini);

        $chain->withLimits(3, 0)->complete(self::request());
        $patient = $chain->complete(self::request());

        self::assertSame('anthropic:opus', $patient->servedBy);
    }

    /** A drain cancels the call: that says nothing about the model, and the next would be cancelled too. */
    #[Test]
    public function a_failure_while_the_worker_drains_sets_nothing_aside_and_asks_no_reserve(): void
    {
        $claude = new ScriptedProvider([LlmResponse::failed('Operation canceled', LlmFailure::Network)], 'anthropic', 'opus');
        $gemini = new ScriptedProvider(['from gemini'], 'gemini', 'flash');
        \Semitexa\Core\Lifecycle\WorkerDrainSignal::begin();
        try {
            $response = $this->chain($claude, $gemini)->complete(self::request());
        } finally {
            \Semitexa\Core\Lifecycle\WorkerDrainSignal::reset();
        }

        self::assertFalse($response->success);
        self::assertSame([], $gemini->requests);
        self::assertFalse($this->health->isBenched('anthropic:opus@'));
    }

    /** @param list<?LlmFailure> $each what each model says of itself */
    #[Test]
    #[DataProvider('refusals')]
    public function it_can_be_asked_while_one_of_its_models_can(array $each, ?LlmFailure $refusal): void
    {
        $chain = $this->chain(...array_map(static fn (?LlmFailure $why): RefusingProvider => new RefusingProvider($why), $each));

        self::assertSame([$refusal, $refusal === null], [$chain->refusal(), $chain->healthCheck()]);
    }

    /** @return iterable<string, array{list<?LlmFailure>, ?LlmFailure}> */
    public static function refusals(): iterable
    {
        yield 'all of them' => [[null, null], null];
        yield 'the reserve' => [[LlmFailure::Unauthorized, null], null];
        yield 'the first choice' => [[null, LlmFailure::Unauthorized], null];
        yield 'none: the first choice says why' => [[LlmFailure::Unauthorized, LlmFailure::Timeout], LlmFailure::Unauthorized];
    }

    #[Test]
    public function a_model_that_was_set_aside_is_asked_about_after_the_others(): void
    {
        [$first, $reserve] = [new RefusingProvider(LlmFailure::Timeout, 'slow'), new RefusingProvider(null, 'reserve')];
        $chain = $this->chain($first, $reserve);
        $this->health->bench(FailoverProvider::benchKey($first), 60);

        self::assertSame([null, 0, 1], [$chain->refusal(), $first->asked, $reserve->asked]);

        $both = $this->chain($first, new RefusingProvider(LlmFailure::Unauthorized, 'other'));
        self::assertSame([LlmFailure::Timeout, 1], [$both->refusal(), $first->asked], 'whoever was asked first, the first choice says why');
    }

    /** Its time ends while the reserve lets a question about it wait. */
    #[Test]
    public function a_model_that_comes_back_while_another_is_asked_about_is_asked_about_as_well(): void
    {
        $back = new RefusingProvider(null, 'back');
        $reserve = new RefusingProvider(LlmFailure::Timeout, 'slow', fn () => $this->health->reset(FailoverProvider::benchKey($back)));
        $chain = $this->chain($back, $reserve);
        $this->health->bench(FailoverProvider::benchKey($back), 60);

        self::assertSame([null, 1, 1], [$chain->refusal(), $reserve->asked, $back->asked]);
    }

    #[Test]
    public function a_model_that_only_says_whether_it_is_there_counts_as_not_reached(): void
    {
        $silent = $this->createStub(LlmProviderInterface::class);
        $silent->method('healthCheck')->willReturn(false);

        self::assertSame(LlmFailure::Network, $this->chain($silent)->refusal());
        self::assertNull($this->chain($silent, new TextOnlyProvider())->refusal());
    }

    #[Test]
    public function a_model_that_throws_does_not_keep_the_reserve_from_being_asked(): void
    {
        $response = $this->chain(new ThrowingProvider(), new ScriptedProvider(['from gemini'], 'gemini', 'flash'))->complete(self::request());

        self::assertSame('gemini:flash', $response->servedBy);
    }

    private function chain(LlmProviderInterface ...$providers): FailoverProvider
    {
        return new FailoverProvider(array_values($providers), $this->health, benchSeconds: 300);
    }

    private static function request(): LlmRequest
    {
        return new LlmRequest('system', 'hello');
    }
}

/** A provider that says of itself why it cannot be asked. */
final class RefusingProvider implements LlmProviderInterface, SupportsConnectionsInterface
{
    public int $asked = 0;

    /** @param (\Closure(): void)|null $meanwhile what happens while it is asked */
    public function __construct(private readonly ?LlmFailure $why, private readonly string $model = 'm', private readonly ?\Closure $meanwhile = null) {}

    public static function type(): LlmProviderType { return new LlmProviderType('refusing', 'Refusing', '', 'm', false); }
    public function withConnection(LlmConnection $connection): static { return $this; }
    public function connectionMark(): string { return ''; }
    public function refusal(?string $model = null): ?LlmFailure
    {
        $this->asked++;
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }

        return $this->why;
    }

    public function name(): string { return 'refusing'; }
    public function baseUrl(): string { return ''; }
    public function model(): string { return $this->model; }
    public function healthCheck(): bool { return $this->why === null; }
    public function complete(LlmRequest $request): LlmResponse { return new LlmResponse('ok', true); }
}

/** A provider without native tools, such as Ollama. */
final class TextOnlyProvider implements LlmProviderInterface
{
    public int $calls = 0;

    public function name(): string { return 'local'; }
    public function baseUrl(): string { return ''; }
    public function model(): string { return 'gemma'; }
    public function healthCheck(): bool { return true; }

    public function complete(LlmRequest $request): LlmResponse
    {
        $this->calls++;

        return new LlmResponse('ok', true);
    }
}

/** Records the limits withLimits() hands it. */
final class LimitedProvider implements LlmProviderInterface
{
    public ?int $timeout = null;
    public ?int $retries = null;
    public ?int $maxTokens = null;
    public ?bool $thinking = null;

    public function __construct(private readonly string $name) {}

    public function withLimits(int $timeoutSeconds, int $maxRetries, ?int $maxTokens = null, bool $thinking = true): self
    {
        $clone = clone $this;
        $clone->timeout = $timeoutSeconds;
        $clone->retries = $maxRetries;
        $clone->maxTokens = $maxTokens;
        $clone->thinking = $thinking;

        return $clone;
    }

    public function name(): string { return $this->name; }
    public function baseUrl(): string { return ''; }
    public function model(): string { return 'm'; }
    public function healthCheck(): bool { return true; }
    public function complete(LlmRequest $request): LlmResponse { return new LlmResponse('ok', true); }
}

/** A custom provider that throws instead of answering a failure. */
final class ThrowingProvider implements LlmProviderInterface
{
    public function name(): string { return 'custom'; }
    public function baseUrl(): string { return ''; }
    public function model(): string { return 'x'; }
    public function healthCheck(): bool { return true; }
    public function complete(LlmRequest $request): LlmResponse { throw new \TypeError('a malformed tool declaration'); }
}
