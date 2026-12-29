<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Failover;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Llm\Application\Service\Failover\LlmProviderHealth;
use Semitexa\Llm\Domain\Enum\LlmFailure;

/** Why a call failed decides whether its model is set aside: from the status and the answer, not the wording. */
final class LlmFailureTest extends TestCase
{
    #[Test]
    public function a_failure_is_read_from_what_the_api_answered(): void
    {
        self::assertSame(LlmFailure::Timeout, LlmFailure::fromHttp(0, 'Operation timed out after 30001 milliseconds'));
        self::assertSame(LlmFailure::Network, LlmFailure::fromHttp(0, 'Could not resolve host: api.example'));
        self::assertSame(LlmFailure::Unauthorized, LlmFailure::fromHttp(401));
        self::assertSame(LlmFailure::NoCredit, LlmFailure::fromHttp(402));
        self::assertSame(LlmFailure::NoCredit, LlmFailure::fromHttp(400, '', '{"type":"error","error":{"type":"invalid_request_error","message":"Your credit balance is too low to access the Anthropic API."}}'));
        self::assertSame(LlmFailure::NoCredit, LlmFailure::fromHttp(400, '', '{"type":"error","error":{"type":"invalid_request_error","message":"You have reached your specified API usage limits."}}'), 'a spend cap');
        self::assertSame(LlmFailure::Unauthorized, LlmFailure::fromHttp(400, '', '{"error":{"code":400,"message":"API key not valid. Please pass a valid API key.","status":"INVALID_ARGUMENT","details":[{"reason":"API_KEY_INVALID"}]}}'));
        self::assertSame(LlmFailure::Unauthorized, LlmFailure::fromHttp(403, '', '{"error":{"code":403,"status":"PERMISSION_DENIED","message":"denied"}}'));
        self::assertSame(LlmFailure::Unconfigured, LlmFailure::fromHttp(404, '', '{"error":"model \'gemma\' not found"}'));
        self::assertSame(LlmFailure::ServerError, LlmFailure::fromHttp(529, '', '{"error":{"type":"overloaded_error"}}'));
        self::assertSame(LlmFailure::BadRequest, LlmFailure::fromHttp(400, '', '{"error":{"type":"invalid_request_error","message":"prompt is too long"}}'));
    }

    /** Gemini's every 429 says "check your plan and billing details": read as no credit, a burst set Gemini aside for minutes. */
    #[Test]
    public function the_status_decides_before_the_text(): void
    {
        $minute = '{"error":{"code":429,"message":"You exceeded your current quota, please check your plan and billing details.","status":"RESOURCE_EXHAUSTED","details":[{"violations":[{"quotaId":"GenerateRequestsPerMinutePerProjectPerModel"}]}]}}';
        $day = '{"error":{"code":429,"message":"You exceeded your current quota, please check your plan and billing details.","status":"RESOURCE_EXHAUSTED","details":[{"violations":[{"quotaId":"GenerateRequestsPerDayPerProjectPerModel"}]}]}}';

        self::assertSame(LlmFailure::RateLimited, LlmFailure::fromHttp(429, '', $minute));
        self::assertSame(LlmFailure::QuotaExhausted, LlmFailure::fromHttp(429, '', $day), 'a daily quota will not reset in a minute');
        self::assertSame(LlmFailure::ServerError, LlmFailure::fromHttp(500, '', '{"error":{"message":"billing backend unavailable"}}'));
        self::assertSame(LlmFailure::BadRequest, LlmFailure::fromHttp(400, '', '{"error":{"message":"Unknown field billing_address"}}'));
    }

    /** Told as "too many requests", the model was asked first with every call until the month was over. */
    #[Test]
    #[TestWith(['Your project has exceeded its monthly spending cap. Please go to AI Studio at https://aistudio.google.com/spend to manage your project spend cap.'])]
    #[TestWith(['Monthly Spending Cap reached.'])]
    #[TestWith(['Your prepayment credits are depleted. Please go to AI Studio at https://ai.studio/projects to manage your project and billing.'])]
    public function a_429_that_only_money_ends_is_no_credit(string $said): void
    {
        $body = (string) json_encode(['error' => ['code' => 429, 'message' => $said, 'status' => 'RESOURCE_EXHAUSTED']]);

        self::assertSame(LlmFailure::NoCredit, LlmFailure::fromHttp(429, '', $body));
    }

    /** The OpenAI API gives a spent balance, a cap and too many requests one status; its codes tell them apart. */
    #[Test]
    #[TestWith(['insufficient_quota', 'credit_balance_exhausted', LlmFailure::NoCredit])]
    #[TestWith(['insufficient_quota', '', LlmFailure::NoCredit])]
    #[TestWith(['', 'credit_balance_exhausted', LlmFailure::NoCredit])]
    #[TestWith(['', 'project_spend_limit_exceeded', LlmFailure::NoCredit])]
    #[TestWith(['', 'organization_usage_limit_exceeded', LlmFailure::NoCredit])]
    #[TestWith(['requests', 'rate_limit_exceeded', LlmFailure::RateLimited])]
    #[TestWith(['tokens', 'slow_down', LlmFailure::RateLimited])]
    #[TestWith(['', 'insufficient_quota_of_this_minute', LlmFailure::RateLimited])]
    public function a_429_of_the_openai_api_is_read_by_its_code(string $type, string $code, LlmFailure $expected): void
    {
        $body = (string) json_encode(['error' => ['message' => 'You exceeded your current quota, please check your plan and billing details.', 'type' => $type, 'param' => null, 'code' => $code]]);

        self::assertSame($expected, LlmFailure::fromHttp(429, '', $body));
    }

    /** A code somebody wrote in a message, which the error quotes, is no code of the service's: it set the model aside for everybody. */
    #[Test]
    #[TestWith(['Too many requests. Your input: what does insufficient_quota mean?'])]
    #[TestWith(['Too many requests. Your input: {"code":"insufficient_quota","type":"credit_balance_exhausted"}'])]
    public function a_code_that_is_only_quoted_is_no_code(string $said): void
    {
        $body = (string) json_encode(['error' => ['message' => $said, 'type' => 'requests', 'code' => 'rate_limit_exceeded']]);

        self::assertSame(LlmFailure::RateLimited, LlmFailure::fromHttp(429, '', $body));
    }

    /** A limit of a minute, met by a request about "my daily report", set the model aside for everybody. */
    #[Test]
    #[TestWith(['Rate limit reached. Your input: write my daily report'])]
    #[TestWith(['Rate limit reached. Your input: what is GenerateRequestsPerDay, or requests_per_day?'])]
    #[TestWith(['Rate limit reached. Your input: {"code":"daily_limit_exceeded","status":"RESOURCE_EXHAUSTED"} PerDay'])]
    #[TestWith(['Rate limit reached. Your input: we are over the spending cap, the credits are depleted'])]
    public function words_that_an_error_quotes_say_nothing_of_the_quota(string $said): void
    {
        $body = (string) json_encode(['error' => ['message' => $said, 'type' => 'requests', 'code' => 'rate_limit_exceeded']]);

        self::assertSame(LlmFailure::RateLimited, LlmFailure::fromHttp(429, '', $body));
    }

    /** Gemini names it in the details or in the message, and its endpoint with the API of OpenAI puts the error in a list. */
    #[Test]
    #[TestWith(['{"error":{"code":429,"message":"You exceeded your current quota.","status":"RESOURCE_EXHAUSTED","details":[{"violations":[{"quotaMetric":"generativelanguage.googleapis.com/generate_requests_per_model_per_day"}]}]}}'])]
    #[TestWith(['{"error":{"code":429,"message":"Quota exceeded for metric: generativelanguage.googleapis.com/generate_requests_per_model_per_day, limit: 0","status":"RESOURCE_EXHAUSTED"}}'])]
    #[TestWith(['[{"error":{"code":429,"message":"You exceeded your current quota.","status":"RESOURCE_EXHAUSTED","details":[{"violations":[{"quotaId":"GenerateRequestsPerDayPerProjectPerModel-FreeTier"}]}]}}]'])]
    #[TestWith(['{"error":{"message":"Come back tomorrow","type":"requests_per_day","code":"rate_limit_exceeded"}}'])]
    #[TestWith(['{"error":{"message":"Come back tomorrow","type":"requests","code":"daily_limit_exceeded"}}'])]
    public function a_quota_of_a_day_is_named_by_the_service(string $body): void
    {
        self::assertSame(LlmFailure::QuotaExhausted, LlmFailure::fromHttp(429, '', $body));
    }

    /** What one person wrote was turned away. Read as a refused key, it set the model aside for everybody. */
    #[Test]
    public function a_flagged_message_is_a_refusal_and_not_a_wrong_key(): void
    {
        $flagged = '{"error":{"code":403,"message":"The input was flagged","metadata":{"reasons":["violence"],"flagged_input":"…","provider_name":"One","model_slug":"org/one"}}}';

        self::assertSame(
            [LlmFailure::Refused, LlmFailure::Refused, LlmFailure::Unauthorized, LlmFailure::Unauthorized],
            [
                LlmFailure::fromHttp(403, '', $flagged),
                LlmFailure::fromHttp(403, '', '{"error":{"code":403,"message":"No","metadata":{"error_type":"content_policy_violation"}}}'),
                LlmFailure::fromHttp(403, '', '{"error":{"code":403,"message":"Your key may not do that"}}'),
                LlmFailure::fromHttp(403),
            ],
        );
    }

    #[Test]
    public function only_what_will_repeat_sets_a_model_aside(): void
    {
        $lasting = array_values(array_filter(LlmFailure::cases(), static fn (LlmFailure $f): bool => $f->isLasting()));

        self::assertSame([LlmFailure::Unconfigured, LlmFailure::Unauthorized, LlmFailure::NoCredit, LlmFailure::QuotaExhausted], $lasting, 'a refused request is that request\'s: another may pass');
    }

    #[Test]
    #[RequiresPhpExtension('swoole')]
    public function the_shared_table_is_one_state_for_every_holder(): void
    {
        $table = LlmProviderHealth::createTable();
        $worker1 = new LlmProviderHealth();
        $worker1->useTable($table);
        $worker2 = new LlmProviderHealth();
        $worker2->useTable($table);

        $worker1->bench('anthropic:' . str_repeat('m', 100), 300);
        self::assertTrue($worker2->isBenched('anthropic:' . str_repeat('m', 100)), 'a key longer than a table key still works');

        self::assertFalse($worker2->isSilent('anthropic:' . str_repeat('m', 100)));
        $worker1->bench('ollama:gemma', 30, silent: true);
        self::assertTrue($worker2->isSilent('ollama:gemma'), 'why, too: it gave no answer');

        $worker2->reset();
        self::assertFalse($worker1->isBenched('anthropic:' . str_repeat('m', 100)), 'a reset reaches every worker');
        self::assertFalse($worker1->isBenched('x', time()), 'an unknown model is not set aside');
    }

    /** Billing not enabled, a region not served: every call fails the same way. */
    #[Test]
    public function gemini_s_failed_precondition_is_a_lasting_misconfiguration(): void
    {
        $failure = LlmFailure::fromHttp(400, '', '{"error":{"code":400,"status":"FAILED_PRECONDITION","message":"User location is not supported for the API use."}}');

        self::assertSame(LlmFailure::Unconfigured, $failure);
        self::assertTrue($failure->isLasting());
    }
}
