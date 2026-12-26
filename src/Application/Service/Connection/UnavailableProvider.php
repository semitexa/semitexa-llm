<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Connection;

use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/**
 * Stands where nobody can serve, a stored connection or a name in the settings:
 * each call fails with the reason, so that nobody else answers instead.
 */
final readonly class UnavailableProvider implements LlmProviderInterface, SupportsToolCallingInterface
{
    /** @param string $asked the name that led here, for the log */
    public function __construct(public string $reason, private string $asked = '') {}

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
        return $this->asked;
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
