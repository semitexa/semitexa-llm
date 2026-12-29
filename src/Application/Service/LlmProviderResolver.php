<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Llm\Application\Service\Connection\ConnectionsInUse;
use Semitexa\Llm\Application\Service\Connection\SettingsProviders;
use Semitexa\Llm\Application\Service\Connection\UnavailableProvider;
use Semitexa\Llm\Application\Service\Failover\FailoverProvider;
use Semitexa\Llm\Application\Service\Failover\LlmProviderHealth;
use Semitexa\Llm\Domain\Contract\LlmConnectionSourceInterface;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\LlmRouteOverrideInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Contract\TriesModelsInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Enum\LlmStanding;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmConnectionRefusal;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmSettingsProvider;

/**
 * Selects the active LLM provider from the `LLM_BACKEND` env (`local`,
 * `remote_ollama`, `gemini`, `anthropic`, or one another package brings, see
 * AsLlmProvider), defaulting to local on an unset/unknown value. A caller that
 * routes some of its traffic elsewhere (one feature on Claude while the rest
 * stays on the env backend) names the backend explicitly:
 * `provider(LlmBackend::Anthropic)`, or `provider('acme')`. A name somebody has
 * who cannot be asked (two classes claim it) is not passed over for another
 * provider: each call fails and says why, and so does one that names nobody.
 *
 * A stored connection comes before the env (LlmConnectionSourceInterface, bound
 * by a package that keeps some): the site's own, else the platform's. A site with
 * one of its own is served by its own alone, on every route and for every named
 * backend: when that fails the site is told, and neither the platform's key nor
 * the env's is used instead.
 *
 * Several models at once, with reserves: a feature asks for its route,
 * route('chat'), and an operator decides what serves it —
 * `LLM_ROUTE_CHAT=anthropic:claude-opus-5-5,gemini` asks Claude, then Gemini
 * when Claude fails (a FailoverProvider). A bound LlmRouteOverrideInterface
 * decides before the env (an administrator's setting); a route nobody
 * configured is LLM_BACKEND with the LLM_FALLBACK reserves behind it.
 * provider() stays one model: its callers tune it by its class
 * (withLimits() on a GeminiProvider), which a chain is not.
 *
 * This is the canonical, env-aware seam every consumer should use, over the
 * providers of LlmProviderRegistry. The generated
 * `App\Registry\Contracts\LlmProviderFactory` knows only those that come with
 * this package, and lives in the app namespace. Injecting a bare
 * `LlmProviderInterface` is also wrong here — for a factory-keyed contract that
 * resolves to the priority-default implementation and silently ignores
 * `LLM_BACKEND`, which is exactly the bug this class exists to avoid.
 */
#[AsService]
final class LlmProviderResolver
{
    /** @var array<string, true> what is wrong in the settings and was logged: once per worker, not per call */
    #[WorkerState('Per-worker set of unknown names and ignored models already logged; only ever grows by the distinct entries in the settings.')]
    private static array $warnedUnknown = [];

    #[InjectAsReadonly]
    protected LlmProviderRegistry $providers;

    #[InjectAsReadonly]
    protected LlmProviderHealth $health;

    #[InjectAsReadonly]
    protected LoggerInterface $logger;

    #[InjectAsReadonly(optional: true)]
    protected LlmRouteOverrideInterface $routeOverride;

    #[InjectAsReadonly(optional: true)]
    protected LlmConnectionSourceInterface $connections;

    /** Set only by {@see withProvider()}; null in every production path. */
    #[WorkerState('Test seam set only by withProvider(); production never calls it and resolves from LLM_BACKEND.')]
    private ?LlmProviderInterface $override = null;

    /**
     * Test seam — production always resolves from `LLM_BACKEND`.
     *
     * Every consumer of this resolver reaches a live model, and both this class
     * and its callers are final with concrete provider properties, so anything
     * downstream of it was untestable without a network. The rolling
     * conversation summary is what exposed that: it could never be shown to work
     * except by calling a real model, which is why it sat unproven.
     *
     * Same shape as the ORM and prompt-repository seams elsewhere in the
     * framework: a `with…()` that a test calls and production never does.
     */
    public function withProvider(LlmProviderInterface $provider): self
    {
        $this->override = $provider;

        return $this;
    }

    /**
     * The provider for `$backend`, or the one in use when none is named (the
     * stored connection, else `LLM_BACKEND`): one model, no reserves (route()
     * has them). The test override wins either way, so a test never reaches a
     * network through an explicitly named backend.
     */
    public function provider(LlmBackend|string|null $backend = null): LlmProviderInterface
    {
        return $this->override ?? $this->single(self::nameOf($backend), $this->connections());
    }

    /** @return list<LlmProviderType> the kinds of provider a connection can be made to */
    public function types(): array
    {
        return $this->registry()->types();
    }

    /**
     * The providers that the settings (.env) name, for whatever asks or for one of $routes, and whether each is asked
     * now. For whoever lists the stored connections: an empty list would seem to say that nobody answers. Nobody is
     * asked here, and of a key it is only told that there is none.
     *
     * @param list<string> $routes those the code asks by ({@see LlmRoutes::titles()})
     * @return list<LlmSettingsProvider> those in use first
     */
    public function ofSettings(array $routes = []): array
    {
        $now = $this->connections();
        $found = new SettingsProviders($routes, $now->serving(null) !== null);
        // As it is; then those that would be asked with nothing stored, so that one is told of also when nobody asks it.
        foreach ([$now, ConnectionsInUse::read(null, $this->registry(), null)] as $connections) {
            $told = $connections === $now ? [] : $found->names();
            $asked = array_map(fn (string $route): array => $this->specsOf($route, $connections), $routes);
            if ($connections->serving(null) === null) {
                array_unshift($asked, [$this->registry()->ofSettings()]);
            }
            foreach ($asked as $specs) {
                $members = $this->parse($specs);
                foreach ([false, true] as $picksTool) {
                    $standing = LlmStanding::InUse;
                    foreach ($members as [$name, $model]) {
                        $provider = $picksTool ? $this->decider($name, $model, $connections) : self::switched($this->single($name, $connections), $model);
                        $isStored = $connections->serving($name) !== null;
                        if (!$isStored && !in_array($name, $told, true)) {
                            $found->add($name, $provider, $connections === $now ? $standing : LlmStanding::Unused, $picksTool);
                        }
                        // One of a connection has its key and models there, whatever the settings lack.
                        $answers = $isStored ? !$provider instanceof UnavailableProvider : SettingsProviders::missingOf($provider) === [];
                        $standing = $answers ? LlmStanding::Reserve : $standing;
                    }
                }
            }
        }

        return $found->all();
    }

    /**
     * Whether its provider takes $connection, stored or not yet: the key, and
     * each of the models. Null when it does. One request for a model, a free
     * one where that is an answer; a free one does not tell what is left on the
     * account. The question itself takes the key to the connection's address:
     * whoever lets a person name one decides first whether the key may go there.
     */
    public function check(LlmConnection $connection): ?LlmConnectionRefusal
    {
        $provider = $this->at($connection);
        foreach ($connection->models as $model) {
            $failure = match (true) {
                $provider instanceof TriesModelsInterface => $provider->trial($model),
                $provider instanceof SupportsConnectionsInterface => $provider->refusal($model),
                default => LlmFailure::Unconfigured,
            };
            if ($failure !== null) {
                return new LlmConnectionRefusal($model, $failure);
            }
        }

        return null;
    }

    /**
     * The models of route `$name`, best first, as one provider: the bound
     * LlmRouteOverrideInterface's choice, else the model the stored connection
     * in use has for this route, else `LLM_ROUTE_<NAME>`
     * (`anthropic:claude-opus-5-5,gemini`), else the one in use. Where no
     * list of members was given, the LLM_FALLBACK reserves stand behind it.
     */
    public function route(string $name): LlmProviderInterface
    {
        $connections = $this->connections();

        return $this->built($this->specsOf($name, $connections), false, $connections);
    }

    /**
     * route() for the decider phase: each member on its own decider model
     * (LLM_DECIDER_MODEL_<BACKEND>, see deciderProvider()), so a cheap model
     * picks the tool and the route's strong one writes the reply.
     */
    public function deciderRoute(string $name): LlmProviderInterface
    {
        $connections = $this->connections();

        return $this->built($this->specsOf($name, $connections), true, $connections);
    }

    /**
     * Whether a request on route `$name` may carry native tools: every model
     * of the route takes them. Were one reserve text-only, a request with
     * tools would never reach it (a FailoverProvider skips it), and the
     * route would have no reserve for it. False means: ask for JSON in text.
     */
    public function routeSupportsTools(string $name): bool
    {
        $connections = $this->connections();

        return $this->allTakeTools($this->specsOf($name, $connections), $connections);
    }

    /**
     * The members of route `$name` as configured right now, best first: the
     * bound override's choice, else the stored connection's own model for it,
     * else `LLM_ROUTE_<NAME>`, else the one in use; with LLM_FALLBACK behind
     * where nobody gave a list. Read it once per conversation turn and build both phases
     * from it (fromMembers()), so a setting changed mid-turn cannot split one
     * turn across two sets of models. A stored connection is read by each call
     * all the same: one that is changed or taken away is not used once more.
     *
     * @return list<string> `<backend>` or `<backend>:<model>`
     */
    public function routeSpecs(string $name): array
    {
        return $this->specsOf($name, $this->connections());
    }

    /** @return list<string> */
    private function specsOf(string $name, ConnectionsInUse $connections): array
    {
        $own = $connections->memberFor($name);
        if ($connections->serveAlone()) {
            // The settings and the override are the platform's: they say nothing of a site's own connection.
            return array_filter([$own ?? $connections->kind()]);
        }
        $specs = null;
        if (isset($this->routeOverride)) {
            try {
                $specs = $this->routeOverride->members($name);
            } catch (\Throwable $e) {
                // A setting that cannot be read must not silence the feature.
                // What that hides: the administrator's chosen models are
                // ignored and the env route serves instead, a bug in the
                // override (a TypeError) included; this warning is the only
                // sign of it, and without a logger there is none.
                $this->logger()?->warning('llm.route_override_failed', ['route' => $name, 'error' => $e->getMessage()]);
            }
        }
        $unknown = [];
        if ($specs === null || $this->parse($specs, $unknown) === []) {
            $env = $own !== null ? '' : trim((string) Environment::getEnvValue(LlmRoutes::settingOf($name), ''));
            $specs = $env !== '' ? explode(',', $env) : [];
        }
        if ($this->parse($specs, $unknown) === []) {
            $specs = [$own ?? $connections->kind() ?? $this->registry()->ofSettings(), ...explode(',', (string) Environment::getEnvValue('LLM_FALLBACK', ''))];
        }

        $members = $this->parse($specs, $unknown);
        $unknown = array_values(array_unique($unknown));
        // A typo in a route setting, LLM_ROUTE_* or LLM_FALLBACK was dropped without a word.
        if ($unknown !== []) {
            $this->warnOnce('llm.route_unknown_backend', ['route' => $name, 'unknown' => $unknown]);
        }

        return array_map(
            static fn (array $member): string => $member[0] . ($member[1] !== null ? ':' . $member[1] : ''),
            $members,
        );
    }

    /**
     * $specs (`<backend>` or `<backend>:<model>`, best first) as one provider:
     * the model alone, or a FailoverProvider whose every member but the last
     * gives up at its first failure, so the next one is asked at once. With
     * $decider, each on its decider model (LLM_DECIDER_MODEL_<BACKEND> before
     * a model named in the spec).
     *
     * @param list<string> $specs
     */
    public function fromMembers(array $specs, bool $decider = false): LlmProviderInterface
    {
        return $this->built($specs, $decider, $this->connections());
    }

    /** @param list<string> $specs */
    private function built(array $specs, bool $decider, ConnectionsInUse $connections): LlmProviderInterface
    {
        if ($this->override !== null) {
            return $this->override;
        }
        $members = $this->parse($specs);
        if ($connections->serveAlone()) {
            // Of the members only a model of this connection's kind counts, and only if the connection has it (withModel()).
            $model = ($members[0][0] ?? null) === $connections->kind() ? $members[0][1] ?? null : null;

            return $decider ? $this->decider(null, $model, $connections) : self::switched($this->single(null, $connections), $model);
        }
        if ($members === []) {
            $members = [[$connections->kind() ?? $this->registry()->ofSettings(), null]];
        }
        $providers = [];
        foreach ($members as [$backend, $model]) {
            if ($decider) {
                $providers[] = $this->decider($backend, $model, $connections);
                continue;
            }
            $provider = self::switched($this->single($backend, $connections), $model);
            // `local:<model>` or `remote_ollama:<model>` read as honoured while
            // the provider, which cannot switch, answered on its own model.
            // A decider may replace the spec's model on purpose: not warned.
            if ($model !== null && $provider->model() !== $model && !$provider instanceof UnavailableProvider) {
                $this->warnOnce('llm.route_model_ignored', ['backend' => $backend, 'asked' => $model, 'used' => $provider->model()]);
            }
            $providers[] = $provider;
        }
        // One model at one address is asked once: `gemini` and
        // `gemini:<its default model>`, or two models a decider switched to
        // the same one, were asked twice under one set-aside key.
        $unique = [];
        foreach ($providers as $provider) {
            $unique[FailoverProvider::benchKey($provider)] ??= $provider;
        }
        $providers = array_values($unique);
        if (count($providers) === 1) {
            return $providers[0];
        }
        $last = count($providers) - 1;
        foreach ($providers as $i => $provider) {
            if ($i < $last && method_exists($provider, 'withoutRetries')) {
                $providers[$i] = $provider->withoutRetries();
            }
        }

        return new FailoverProvider($providers, $this->health(), $this->logger());
    }

    /** @param list<string> $specs */
    public function membersSupportTools(array $specs): bool
    {
        return $this->allTakeTools($specs, $this->connections());
    }

    /** @param list<string> $specs */
    private function allTakeTools(array $specs, ConnectionsInUse $connections): bool
    {
        if ($this->override !== null) {
            return $this->override instanceof SupportsToolCallingInterface;
        }
        $members = $connections->serveAlone() ? [] : $this->parse($specs);
        foreach ($members === [] ? [[null, null]] : $members as [$backend]) {
            if (!$this->single($backend, $connections) instanceof SupportsToolCallingInterface) {
                return false;
            }
        }

        return true;
    }

    /** Ask every set-aside model again (after a key or credit was fixed), in every worker. */
    public function resetBenches(): void
    {
        $this->health()->reset();
    }

    /** What serves $backend, or whatever is in use when none is named: a stored connection, else the env's provider. */
    private function single(?string $backend, ConnectionsInUse $connections): LlmProviderInterface
    {
        $connection = $connections->serving($backend);

        return $connection !== null ? $this->at($connection) : $this->registry()->get($backend ?? $this->registry()->ofSettings());
    }

    private function at(LlmConnection $connection): LlmProviderInterface
    {
        if ($connection->provider === ConnectionsInUse::UNREADABLE) {
            return new UnavailableProvider('The connections to model providers cannot be read.');
        }
        if ($connection->keyIsUnusable) {
            return new UnavailableProvider('The connection "' . $connection->name . '" has a key that cannot be used.', $connection->provider);
        }
        $provider = $this->registry()->get($connection->provider);

        return $provider instanceof SupportsConnectionsInterface ? $provider->withConnection($connection) : new UnavailableProvider(
            'The connection "' . $connection->name . '" cannot be used. '
                . ($provider instanceof UnavailableProvider ? $provider->reason : 'The model provider "' . $connection->provider . '" is reached by its settings alone.'),
            $connection->provider,
        );
    }

    /** Read once by each call, and by none again: another connection, or another key, is in use at the next one. */
    private function connections(): ConnectionsInUse
    {
        return ConnectionsInUse::read($this->connections ?? null, $this->registry(), $this->logger());
    }

    /**
     * Two-tier routing (RFC-002 §4.1): the provider for SILENT classification /
     * tool-picking (the decider phase), routed to a cheaper/faster model — the
     * strong {@see provider()} still writes the reply. Falls back to the normal
     * provider when no decider model is configured or the provider can't switch
     * models, so it is safe to call unconditionally.
     *
     * The model is `LLM_DECIDER_MODEL_<BACKEND>` (e.g. `LLM_DECIDER_MODEL_ANTHROPIC`)
     * when set. The plain `LLM_DECIDER_MODEL` applies only to the `LLM_BACKEND`
     * provider: it names a model of THAT provider, and handing a Gemini model id
     * to Claude would fail every decider call. Through a stored connection
     * either counts only when the connection has that model.
     */
    public function deciderProvider(LlmBackend|string|null $backend = null): LlmProviderInterface
    {
        return $this->override ?? $this->decider(self::nameOf($backend), null, $this->connections());
    }

    /** $backend's provider on the decider model of the kind that serves it; $model, when given, if none is configured. */
    private function decider(?string $backend, ?string $model, ConnectionsInUse $connections): LlmProviderInterface
    {
        $kind = $connections->serving($backend)->provider ?? $backend ?? $this->registry()->ofSettings();

        return self::switched(self::switched($this->single($backend, $connections), $model), $this->registry()->deciderModelOf($kind));
    }

    /**
     * Whether `$backend` (or the one in use) takes native tool declarations and
     * answers with a structured tool call. Callers send tools only where this is
     * true, and fall back to JSON-in-text otherwise.
     */
    public function supportsTools(LlmBackend|string|null $backend = null): bool
    {
        return $this->single(self::nameOf($backend), $this->connections()) instanceof SupportsToolCallingInterface;
    }

    /** The kind of provider in use: the stored connection's, else `LLM_BACKEND`; null when it is none of those that come with this package. */
    public function backend(): ?LlmBackend
    {
        return LlmBackend::tryFrom($this->connections()->serving(null)->provider ?? $this->registry()->ofSettings());
    }

    private static function nameOf(LlmBackend|string|null $backend): ?string
    {
        return $backend instanceof LlmBackend ? $backend->value : $backend;
    }

    /**
     * `<backend>` or `<backend>:<model>`; an unknown backend is left out
     * rather than read as `local`, which would quietly answer for it, and
     * named in $unknown. One that is there but cannot be asked stays, and says
     * why when it is its turn. A member named twice is asked once: it is one
     * model at one address, set aside under one key.
     *
     * @param list<string> $specs
     * @param list<string> $unknown
     * @param-out list<string> $unknown
     * @return list<array{string, ?string}>
     */
    private function parse(array $specs, array &$unknown = []): array
    {
        $members = [];
        foreach ($specs as $spec) {
            [$name, $model] = array_map('trim', explode(':', trim($spec), 2)) + [1 => ''];
            if ($name === '') {
                continue;
            }
            $backend = strtolower($name);
            if (!$this->registry()->isDeclared($backend)) {
                $unknown[] = $name;
                continue;
            }
            $members[$backend . ':' . $model] ??= [$backend, $model !== '' ? $model : null];
        }

        return array_values($members);
    }

    /** $provider on $model, when it can switch; as it is otherwise. */
    private static function switched(LlmProviderInterface $provider, ?string $model): LlmProviderInterface
    {
        if ($model !== null && method_exists($provider, 'withModel')) {
            $switched = $provider->withModel($model);
            if ($switched instanceof LlmProviderInterface) {
                return $switched;
            }
        }

        return $provider;
    }

    /** @param array<string, mixed> $context */
    private function warnOnce(string $message, array $context): void
    {
        $said = $message . serialize($context);
        if (!isset(self::$warnedUnknown[$said])) {
            self::$warnedUnknown[$said] = true;
            $this->logger()?->warning($message, $context);
        }
    }

    private function logger(): ?LoggerInterface
    {
        return isset($this->logger) ? $this->logger : null;
    }

    private function health(): LlmProviderHealth
    {
        // Tests build the resolver by hand; the container always injects it.
        return isset($this->health) ? $this->health : ($this->health = new LlmProviderHealth());
    }

    private function registry(): LlmProviderRegistry
    {
        // A test that gives its own provider (withProvider()) builds the resolver by hand; the container always injects it.
        return isset($this->providers) ? $this->providers : ($this->providers = LlmProviderRegistry::of([]));
    }
}
