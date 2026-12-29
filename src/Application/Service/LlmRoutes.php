<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Llm\Attribute\AsksLlmRoute;

/** The routes by which the installed code asks a model: every #[AsksLlmRoute], whichever package it comes from. */
#[AsService]
final class LlmRoutes
{
    #[InjectAsReadonly]
    protected ClassDiscovery $discovery;

    /** @var array<string, string>|null null = not read yet */
    private ?array $titles = null;

    /** The setting that names the models of $route. */
    public static function settingOf(string $route): string
    {
        return 'LLM_ROUTE_' . strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $route));
    }

    /**
     * Empty also while the classes cannot be looked for (a worker told to leave stops half way); the next question
     * looks again then. So a route that is missing here says nothing of a model already chosen for it.
     *
     * @return array<string, string> route => what it is for, in English; by that text
     */
    public function titles(): array
    {
        if ($this->titles !== null) {
            return $this->titles;
        }
        try {
            $classes = $this->discovery->findClassesWithAttribute(AsksLlmRoute::class);
        } catch (\Throwable) {
            return [];
        }
        sort($classes); // two classes may ask by one route: the text is then the same one's in every worker
        $titles = [];
        foreach ($classes as $class) {
            foreach (class_exists($class) ? (new \ReflectionClass($class))->getAttributes(AsksLlmRoute::class) : [] as $attribute) {
                $route = $attribute->newInstance();
                $titles[$route->name] ??= $route->title;
            }
        }
        asort($titles, SORT_NATURAL | SORT_FLAG_CASE);

        return $this->titles = $titles;
    }
}
