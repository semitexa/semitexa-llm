<?php

declare(strict_types=1);

namespace Semitexa\Llm\Attribute;

use Attribute;

/**
 * On a class that asks a model by a route: which one, and what for, as a person would call it.
 *
 *     #[AsService]
 *     #[AsksLlmRoute('seo', title: 'Texts for search engines')]
 *     final class SeoWriter { ... $this->providers->route('seo')->complete(...) ... }
 *
 * LlmRoutes lists them, so that whoever keeps the connections to model providers can offer a model for each: the
 * "AI providers" window of semitexa/os does. A route nobody declares works all the same, by `LLM_ROUTE_<NAME>`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class AsksLlmRoute
{
    /**
     * @param string $name as it is given to LlmProviderResolver::route()
     * @param string $title in English, for a person who chooses a model for it
     */
    public function __construct(public string $name, public string $title) {}
}
