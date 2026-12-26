<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Llm\Application\Service\Connection\ConnectionsInUse;
use Semitexa\Llm\Application\Service\Connection\UnavailableProvider;
use Semitexa\Llm\Application\Service\Failover\FailoverProvider;
use Semitexa\Llm\Application\Service\Failover\LlmProviderHealth;
use Semitexa\Llm\Domain\Contract\LlmConnectionSourceInterface;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\LlmRouteOverrideInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmConnectionRefusal;
use Semitexa\Llm\Domain\Model\LlmProviderType;

/**
 * Selects the active LLM provider from the `LLM_BACKEND` env
 * (`local` | `remote_ollama` | `gemini` | `anthropic`), defaulting to local on an
 * unset/unknown value. A caller that routes some of its traffic elsewhere (one
 * feature on Claude while the rest stays on the env backend) names the backend
 * explicitly: `provider(LlmBackend::Anthropic)`.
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
 * This is the canonical, env-aware seam every consumer should use. We inject the
 * concrete providers directly rather than the generated factory contract:
 * `FactoryLlmProviderInterface` is not a regular injectable binding, and the
 * generated `App\Registry\Contracts\LlmProviderFactory` lives in the app
 * namespace (a package cannot depend on it). Injecting a bare
 * `LlmProviderInterface` is also wrong here — for a factory-keyed contract that
 * resolves to the priority-default implementation and silently ignores
 * `LLM_BACKEND`, which is exactly the bug this class exists to avoid.
 */
#[AsService]
final class LlmProviderResolver
{
    /** @var array<string, true> route and unknown names, and models a provider could not switch to, already warned about: logged once per worker, not per call */
    #[WorkerState('Per-worker set of route typos and ignored models already logged; only ever grows by the distinct entries in the settings.')]
    private static array $warnedUnknown = [];

    #[InjectAsReadonly]
    protected LocalOllamaProvider $local;

    #[InjectAsReadonly]
    protected RemoteOllamaProvider $remote;

    #[InjectAsReadonly]
    protected GeminiProvider $gemini;

    #[InjectAsReadonly]
    protected AnthropicProvider $anthropic;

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
    public function provider(?LlmBackend $backend = null): LlmProviderInterface
    {
        return $this->override ?? $this->single($backend, $this->connections());
    }

    /** @return list<LlmProviderType> the kinds of provider a connection can be made to */
    public function types(): array
    {
        return [GeminiProvider::type(), AnthropicProvider::type(), RemoteOllamaProvider::type()];
    }

    /**
     * Whether its provider takes $connection, stored or not yet: the key, and
     * each of the models. Null when it does. One free request for a model; what
     * is left on the account a provider tells only of a real call. The question
     * itself takes the key to the connection's address: whoever lets a person
     * name one decides first whether the key may go there.
     */
    public function check(LlmConnection $connection): ?LlmConnectionRefusal
    {
        $provider = $this->at($connection);
        foreach ($connection->models as $model) {
            $failure = $provider instanceof SupportsConnectionsInterface ? $provider->refusal($model) : LlmFailure::Unconfigured;
            if ($failure !== null) {
                return new LlmConnectionRefusal($model, $failure);
            }
        }

        return null;
    }

    /**
     * The models of route `$name`, best first, as one provider: the bound
     * LlmRouteOverrideInterface's choice, else `LLM_ROUTE_<NAME>`
     * (`anthropic:claude-opus-5-5,gemini`), else the one in use and the
     * LLM_FALLBACK reserves.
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
     * bound override's choice, else `LLM_ROUTE_<NAME>`, else the one in use and
     * LLM_FALLBACK. Read it once per conversation turn and build both phases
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
        if ($specs === null || self::parse($specs, $unknown) === []) {
            $env = trim((string) Environment::getEnvValue('LLM_ROUTE_' . strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $name)), ''));
            $specs = $env !== '' ? explode(',', $env) : [];
        }
        if (self::parse($specs, $unknown) === []) {
            $specs = [($connections->kind() ?? self::ofSettings())->value, ...explode(',', (string) Environment::getEnvValue('LLM_FALLBACK', ''))];
        }

        $members = self::parse($specs, $unknown);
        $unknown = array_values(array_unique($unknown));
        // A typo in a route setting, LLM_ROUTE_* or LLM_FALLBACK was dropped without a word.
        $warning = $name . "\0" . implode(',', $unknown);
        if ($unknown !== [] && !isset(self::$warnedUnknown[$warning])) {
            self::$warnedUnknown[$warning] = true;
            $this->logger()?->warning('llm.route_unknown_backend', ['route' => $name, 'unknown' => $unknown]);
        }

        return array_map(
            static fn (array $member): string => $member[0]->value . ($member[1] !== null ? ':' . $member[1] : ''),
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
        if ($connections->serveAlone()) {
            return $decider ? $this->decider(null, null, $connections) : $this->single(null, $connections);
        }
        $members = self::parse($specs);
        if ($members === []) {
            $members = [[$connections->kind() ?? self::ofSettings(), null]];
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
            $warning = "model\0" . $backend->value . "\0" . (string) $model;
            if ($model !== null && $provider->model() !== $model && !isset(self::$warnedUnknown[$warning])) {
                self::$warnedUnknown[$warning] = true;
                $this->logger()?->warning('llm.route_model_ignored', ['backend' => $backend->value, 'asked' => $model, 'used' => $provider->model()]);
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
        $members = $connections->serveAlone() ? [] : self::parse($specs);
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
    private function single(?LlmBackend $backend, ConnectionsInUse $connections): LlmProviderInterface
    {
        $connection = $connections->serving($backend);

        return $connection !== null ? $this->at($connection) : $this->withSettings($backend ?? self::ofSettings());
    }

    /** The env's provider of this kind. */
    private function withSettings(LlmBackend $backend): LlmProviderInterface
    {
        return match ($backend) {
            LlmBackend::RemoteOllama => $this->remote,
            LlmBackend::Gemini => $this->gemini,
            LlmBackend::Anthropic => $this->anthropic,
            LlmBackend::Local => $this->local,
        };
    }

    private function at(LlmConnection $connection): LlmProviderInterface
    {
        if ($connection->provider === ConnectionsInUse::UNREADABLE) {
            return new UnavailableProvider('The connections to model providers cannot be read.');
        }
        $backend = LlmBackend::tryFrom($connection->provider);
        $provider = $backend !== null ? $this->withSettings($backend) : null;

        return $provider instanceof SupportsConnectionsInterface
            ? $provider->withConnection($connection)
            : new UnavailableProvider('The connection "' . $connection->name . '" is to a provider this application does not have: ' . $connection->provider . '.');
    }

    /** Read once by each call, and by none again: another connection, or another key, is in use at the next one. */
    private function connections(): ConnectionsInUse
    {
        return ConnectionsInUse::read($this->connections ?? null, $this->logger());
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
    public function deciderProvider(?LlmBackend $backend = null): LlmProviderInterface
    {
        return $this->override ?? $this->decider($backend, null, $this->connections());
    }

    /** $backend's provider on the decider model of the kind that serves it; $model, when given, if none is configured. */
    private function decider(?LlmBackend $backend, ?string $model, ConnectionsInUse $connections): LlmProviderInterface
    {
        $connection = $connections->serving($backend);
        $kind = $connection === null ? $backend ?? self::ofSettings() : LlmBackend::tryFrom($connection->provider);

        return self::switched(self::switched($this->single($backend, $connections), $model), $kind === null ? null : self::deciderModel($kind));
    }

    /**
     * Whether `$backend` (or the one in use) takes native tool declarations and
     * answers with a structured tool call. Callers send tools only where this is
     * true, and fall back to JSON-in-text otherwise.
     */
    public function supportsTools(?LlmBackend $backend = null): bool
    {
        return $this->single($backend, $this->connections()) instanceof SupportsToolCallingInterface;
    }

    /** The kind of provider in use: the stored connection's, else `LLM_BACKEND`. */
    public function backend(): LlmBackend
    {
        return $this->connections()->kind() ?? self::ofSettings();
    }

    private static function ofSettings(): LlmBackend
    {
        return LlmBackend::tryFrom(Environment::getEnvValue('LLM_BACKEND') ?? LlmBackend::Local->value)
            ?? LlmBackend::Local;
    }

    /**
     * `<backend>` or `<backend>:<model>`; an unknown backend is left out
     * rather than read as `local`, which would quietly answer for it, and
     * named in $unknown. A member named twice is asked once: it is one model
     * at one address, set aside under one key.
     *
     * @param list<string> $specs
     * @param list<string> $unknown
     * @param-out list<string> $unknown
     * @return list<array{LlmBackend, ?string}>
     */
    private static function parse(array $specs, array &$unknown = []): array
    {
        $members = [];
        foreach ($specs as $spec) {
            [$name, $model] = array_map('trim', explode(':', trim($spec), 2)) + [1 => ''];
            if ($name === '') {
                continue;
            }
            $backend = LlmBackend::tryFrom(strtolower($name));
            if ($backend === null) {
                $unknown[] = $name;
                continue;
            }
            $members[$backend->value . ':' . $model] ??= [$backend, $model !== '' ? $model : null];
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

    private function logger(): ?LoggerInterface
    {
        return isset($this->logger) ? $this->logger : null;
    }

    private function health(): LlmProviderHealth
    {
        // Tests build the resolver by hand; the container always injects it.
        return isset($this->health) ? $this->health : ($this->health = new LlmProviderHealth());
    }

    private static function deciderModel(LlmBackend $backend): ?string
    {
        $candidates = ['LLM_DECIDER_MODEL_' . strtoupper($backend->value)];
        if ($backend === self::ofSettings()) {
            $candidates[] = 'LLM_DECIDER_MODEL';
        }
        foreach ($candidates as $key) {
            $model = Environment::getEnvValue($key);
            if ($model !== null && trim($model) !== '') {
                return trim($model);
            }
        }

        return null;
    }
}
