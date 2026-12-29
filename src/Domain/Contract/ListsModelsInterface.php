<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Contract;

use Semitexa\Llm\Domain\Model\LlmModelList;

/**
 * A provider that can say which models it has for a key, so that a person chooses among them and need not know their
 * names. One without it is asked nothing, and names are typed.
 */
interface ListsModelsInterface
{
    /**
     * Free, as nothing is generated. That a model is in the list does not say that the key is good for it: some services
     * list their models to anybody ({@see TriesModelsInterface}).
     */
    public function models(): LlmModelList;
}
