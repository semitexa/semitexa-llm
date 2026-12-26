<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Connection;

use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/**
 * Stands where a stored connection cannot serve: each call fails with the
 * reason, so that nobody else's key answers instead of it.
 */
final readonly class UnavailableProvider implements LlmProviderInterface, SupportsToolCallingInterface
{
    public function __construct(private string $reason) {}

    public function name(): string
    {
        return 'unavailable';
    }

    public function baseUrl(): string
    {
        return '';
    }

    public function model(): string
    {
        return '';
    }

    public function healthCheck(): bool
    {
        return false;
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        return new LlmResponse(content: '', success: false, error: $this->reason, latencyMs: 0, failure: LlmFailure::Unconfigured);
    }
}
