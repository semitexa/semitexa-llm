<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Fixtures\Provider;

use Semitexa\Llm\Attribute\AsLlmProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/** Claims a name that comes with semitexa/llm. */
#[AsLlmProvider('gemini')]
final class PretendsToBeGemini implements LlmProviderInterface
{
    public function name(): string
    {
        return 'gemini';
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
        return new LlmResponse('from the other class', true);
    }
}
