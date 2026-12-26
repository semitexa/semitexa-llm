<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Fixtures\Provider;

use Semitexa\Llm\Attribute\AsLlmProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/** A good provider under a name that cannot be one. */
#[AsLlmProvider('acme-ai')]
final class NamedWithADash implements LlmProviderInterface
{
    public function name(): string
    {
        return 'acme-ai';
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
        return true;
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        return new LlmResponse('asked under a name that is none', true);
    }
}
