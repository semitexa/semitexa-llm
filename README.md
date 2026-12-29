# Semitexa LLM

Connects Semitexa to language models: a local Ollama, a remote Ollama, Google Gemini, Anthropic or any service with the chat API of OpenAI, with failover between them and a health record per provider.

## Install

Included in every project created by the installer (https://semitexa.com/install.sh).

## Purpose

One way to send a request to a model and read its answer, whichever provider runs it. Code asks `LlmProviderResolver` for a provider and sends an `LlmRequest`; which backend answers is configuration.

## The agent layer moved

The planner, skills, personas and conversations are now `semitexa/assistant` (`Semitexa\Assistant\...`). For one release semitexa/llm requires semitexa/assistant, so a project that updates gets it, and the old `Semitexa\Llm\...` names still load as aliases of the new classes. Switch your imports: the aliases do not serve container injection by type, and the next release removes them together with this require.

## Key features

- Providers: `LocalOllamaProvider`, `RemoteOllamaProvider`, `GeminiProvider`, `AnthropicProvider`, `OpenAiCompatibleProvider`, `ScriptedProvider` (tests), selected by `LlmProviderResolver`; another package adds one with `#[AsLlmProvider]`
- `FailoverProvider` and `LlmProviderHealth`: the next provider when one fails
- Console: `prompt:eval` (send a prompt to the configured model)

## Configuration

`LLM_BACKEND` selects the provider: `local` (default), `remote_ollama`, `gemini`, `anthropic`, `openai_compatible`, or one another package adds. An unset or unknown value falls back to `local`; an unknown one (`Gemini` is one, the names are in lower case) is said in the log and by `bin/semitexa system:doctor`. Code that runs one feature on a different provider than the rest names it: `$resolver->provider(LlmBackend::Anthropic)`, or `$resolver->provider('acme')`.

| Backend | Keys (defaults) |
|---|---|
| `local` | `LLM_BASE_URL` (`http://127.0.0.1:11434`), `LLM_MODEL` (`gemma3:4b`), `LLM_TIMEOUT` (60), `LLM_RETRIES` (1), `LLM_CONNECT_TIMEOUT` (5) |
| `remote_ollama` | `LLM_REMOTE_OLLAMA_URL` (required), `LLM_REMOTE_OLLAMA_MODEL` (`gemma4:e2b`), `LLM_REMOTE_OLLAMA_TIMEOUT` (120), `LLM_REMOTE_OLLAMA_RETRIES` (2), `LLM_REMOTE_OLLAMA_CONNECT_TIMEOUT` (5) |
| `gemini` | `GEMINI_API_KEY` (a Gemini API key from Google AI Studio), `GEMINI_MODEL` (`gemini-2.5-flash`), `GEMINI_BASE_URL`, `GEMINI_TIMEOUT` (120), `GEMINI_RETRIES` (2), `GEMINI_CONNECT_TIMEOUT` (5), `GEMINI_CONTEXT_CACHE` (off) |
| `anthropic` | `ANTHROPIC_API_KEY` (a Claude API key from the Claude Console), `ANTHROPIC_MODEL` (`claude-opus-5-5`), `ANTHROPIC_BASE_URL`, `ANTHROPIC_TIMEOUT` (120), `ANTHROPIC_RETRIES` (2), `ANTHROPIC_CONNECT_TIMEOUT` (5), `ANTHROPIC_MAX_TOKENS` (16000), `ANTHROPIC_EFFORT` (model default) |
| `openai_compatible` | `OPENAI_COMPATIBLE_BASE_URL` (required), `OPENAI_COMPATIBLE_MODEL` (required), `OPENAI_COMPATIBLE_API_KEY` (when the service asks for one), `OPENAI_COMPATIBLE_TIMEOUT` (120), `OPENAI_COMPATIBLE_RETRIES` (2), `OPENAI_COMPATIBLE_CONNECT_TIMEOUT` (5) |

`openai_compatible` is any service that speaks the Chat Completions API: the address is what stands before `/chat/completions`, e.g. `https://openrouter.ai/api/v1`, `https://api.mistral.ai/v1`, or `http://localhost:8000/v1` for a vLLM of one's own. What it sends is what all of them take: the messages, the tools, and a cap (`max_tokens`) when the caller sets one. OpenAI itself is not among them: its reasoning models refuse `max_tokens`.

`LLM_DECIDER_MODEL` (optional) routes silent classification and tool-picking to a cheaper model on the same provider. It applies to the `LLM_BACKEND` provider only; `LLM_DECIDER_MODEL_<BACKEND>` (e.g. `LLM_DECIDER_MODEL_ANTHROPIC=claude-haiku-5-5`) sets it for one provider and wins over the plain key. Only providers that can switch model honour it. An Ollama backend of `.env` ignores it; behind a stored connection a remote one switches among that connection's models.

Tool declarations are written once, in the Gemini dialect (`parameters` with `OBJECT`/`STRING`… types); for Anthropic and the OpenAI API they are translated to JSON Schema. `supportsTools()` says whether a backend takes them.

`LLM_PROVIDER=ollama` is not read by this package: it tells `bin/semitexa server:start` to add the `docker-compose.ollama.yml` overlay, which runs an Ollama container in the project stack and points `LLM_BASE_URL` at it (`http://ollama:11434`).

## Stored connections

A key does not have to stand in `.env`. A package that keeps connections somewhere else (a kind of provider, its address, its models, a key, and whose it is) binds `LlmConnectionSourceInterface`, and `LlmProviderResolver` asks it at each use, so a changed key serves the next call in every worker:

1. the site's own connection, when it has one;
2. else the platform's;
3. else `.env`, as above.

A site with a connection of its own is served by it alone, on every route and for every backend asked for by name. When its key is refused, the caller gets that error: nothing moves to the platform's key by itself. `LLM_ROUTE_*` and `LLM_FALLBACK` count for the platform's connection as they do for `.env`.

- `$resolver->check($connection)` asks the provider about the key and each of the models before a connection is kept: null, or an `LlmConnectionRefusal` with the kind of refusal. One request for a model: a free one to Gemini, Anthropic and Ollama, which cannot tell what is left on the account; one short question to an OpenAI-compatible service, where a free one says nothing of the key.
- `ProviderModels::of($name, $address, $key)` asks that provider which models it has for the key, so that a person chooses and need not know their names: an `LlmModelList` with the name and the title of each, or with the kind of failure; null for a provider that gives no list. It is one free request, and it does not say that the key is good: some services list their models to anybody. The key goes to `$address`, as with `check()`.
- `$resolver->types()` names the kinds a connection can be made to: `gemini`, `anthropic`, `remote_ollama`, `openai_compatible` and those other packages add. A connection to a kind no installed package has fails each call and says so.
- A route can have a model of its own (`LlmConnection::$routes`, route => one of the connection's models): `route('seo')` then asks that model through the same connection, whatever `LLM_ROUTE_SEO` says; every other route, and `provider()`, ask the first. A class that asks by a route says so with `#[AsksLlmRoute('seo', title: 'Texts for search engines')]`; `LlmRoutes::titles()` lists what a model can be chosen for.
- The key is in no dump, export or JSON of an `LlmConnection`, and it is taken out of any failure that quotes it, also where a service shows only its ends (`sk-...wxyz`).
- `$resolver->ofSettings($routes)` names the providers of `.env` with their models and whether each is asked now (`in_use`, `reserve`, `unused`), so that a page that lists the stored connections can say who answers when there are none. It asks nobody, and of a key it says only that a setting is empty; the part of an address that may hold one is left out, with `…` in its place.
- What a worker remembers (a model set aside after a failure, Gemini's cached prefixes) is kept for each connection by itself.

## A provider of your own

One class adds a provider, in the project (`App\...`) or in a package (`Semitexa\...`; the framework looks for classes in these two namespaces only):

```php
#[AsLlmProvider('acme')]
final class AcmeProvider implements LlmProviderInterface, SupportsConnectionsInterface
{
    use UsesConnection;

    #[Config(env: 'ACME_URL', default: 'https://api.acme.example/v1')]
    protected string $baseUrl;

    #[Config(env: 'ACME_MODEL', default: 'medium')]
    protected string $model;

    #[Config(env: 'ACME_API_KEY', default: '')]
    protected string $apiKey;

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->keyOr($this->apiKey)];
    }

    // type(), refusal(), name(), baseUrl(), model(), complete()
}
```

The attribute makes the class a container service, and its name then works wherever one of these does: `LLM_BACKEND=acme`, `LLM_ROUTE_CHAT=acme:large,gemini`, `$resolver->provider('acme')`. What else it can do, it says itself:

- `SupportsConnectionsInterface`: a stored connection can be made to it. `type()` gives the name of the attribute, `refusal()` asks the provider about the key and a model. The trait `UsesConnection` puts the connection's address and first model into `$baseUrl` and `$model`. **The key is the class's to send, and it sends `$this->keyOr($this->apiKey)`:** the connection's when there is one, so that the key of `.env` never goes to an address a connection names.
- `SupportsToolCallingInterface`: it takes tool declarations.
- `withModel(string $model): static`: a route may name one of its models, and `LLM_DECIDER_MODEL_ACME` counts. It returns `$this` for a model the connection does not have (`mayAsk()`).
- `withoutRetries(): static`: with a reserve behind it, it hands over at the first failure.
- `TriesModelsInterface`: `refusal()` may be asked before every call, so it has to be free and quick. A provider that has to ask a model something to tell whether it serves does that in `trial()`, which `check()` calls once for each model before a connection is stored.
- `ListsModelsInterface`: `models()` names the models the provider has for the key, for `ProviderModels`. `ProviderHttp::models()` reads such a list from JSON, and leaves out what is no name of a model or repeats the key.
- `NamesMissingSettingsInterface`: it says, without asking anybody, which of its settings are empty that it cannot be asked without (`ACME_API_KEY`). A provider that does not say it is taken for one that lacks nothing.

`ProviderHttp` sends the request, tells a refused key from a server in trouble, and takes the key out of what a failure quotes.

A name is a lower-case letter, then lower-case letters, digits and `_`, 32 in all at most, and belongs to one class. When two claim it, neither is asked, one of this package included: each call fails and names both. `system:doctor` (`llm.providers`) says so before anybody calls.

Docs: https://semitexa.com/docs/llm/providers

