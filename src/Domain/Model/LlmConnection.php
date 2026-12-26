<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Model;

use Semitexa\Llm\Domain\Contract\LlmConnectionSourceInterface;

/**
 * One way to reach a model provider: the kind of provider, its address, its
 * models, a key, and whose it is. Where they are kept is a package's own
 * matter ({@see LlmConnectionSourceInterface}); without one, .env decides.
 *
 * The key is given out by {@see key()} alone, to the provider that sends it: no
 * dump, export or JSON of a connection shows it, and serialize() refuses.
 */
final readonly class LlmConnection
{
    /** @var non-empty-list<string> all it may be asked for; the first one, unless a caller names another */
    public array $models;

    /** @var array<string, string> route => the one of $models that serves it; a route that is not here is served by the first */
    public array $routes;

    private ?\SensitiveParameterValue $key;

    /**
     * @param string $provider the kind: {@see LlmProviderType::$name}
     * @param string $name what its owner calls it, for lists and errors
     * @param list<string> $models at least one
     * @param string $address '' = the provider's own
     * @param string|null $key null = none: a provider that needs a key refuses then
     * @param string|null $owner the site it belongs to; null = the platform, for each site without one of its own
     * @param string $revision another one after each change, so that nothing remembered of the old key is held against the new
     * @param array<string, string> $routes the model for what asks by a route (LlmProviderResolver::route()); one that is not among $models is left out
     * @param bool $keyIsUnusable it was given a key that cannot be used now, as one that no longer opens: nobody is asked through it then, be it a provider that would answer without a key
     * @throws \InvalidArgumentException when it names no model
     */
    public function __construct(
        public string $id,
        public string $provider,
        public string $name,
        array $models,
        public string $address = '',
        #[\SensitiveParameter]
        ?string $key = null,
        public ?string $owner = null,
        public string $revision = '',
        array $routes = [],
        public bool $keyIsUnusable = false,
    ) {
        if ($models === []) {
            throw new \InvalidArgumentException('A connection to a model provider names at least one model.');
        }
        $this->models = $models;
        $this->routes = array_filter($routes, static fn (string $model): bool => in_array($model, $models, true));
        $this->key = $key === null ? null : new \SensitiveParameterValue($key);
    }

    /** '' when there is none. */
    public function key(): string
    {
        $key = $this->key?->getValue();

        return is_string($key) ? $key : '';
    }

    /**
     * What a worker remembers of a provider (a model set aside, a cached
     * prefix, its health) is kept under this, so that one connection's is never
     * taken for another's, nor one site's for another site's of the same id.
     * Never empty; says nothing of the key. The parts are encoded, or "a/b" and "c" would be marked as "a" and "b/c".
     */
    public function mark(): string
    {
        return rawurlencode($this->id) . '/' . rawurlencode($this->revision) . ($this->owner === null ? '' : '@' . rawurlencode($this->owner));
    }
}
