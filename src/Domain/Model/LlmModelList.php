<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Model;

use Semitexa\Llm\Domain\Enum\LlmFailure;

/** The models a provider has for a key, or why it did not say. The words are the provider's own: whoever shows them escapes them. */
final readonly class LlmModelList
{
    /**
     * @param list<array{name: string, title: string}> $models in the provider's order; `name` is what it is asked by, `title` what people call it, '' when that is the name
     * @param LlmFailure|null $failure null = it answered, with a list that may be empty
     */
    public function __construct(
        public array $models,
        public ?LlmFailure $failure = null,
    ) {}
}
