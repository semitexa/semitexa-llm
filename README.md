# Semitexa LLM

Connects Semitexa to language models: a local Ollama, a remote Ollama, Google Gemini or Anthropic, with failover between them and a health record per provider.

## Install

Included in every project created by the installer (https://semitexa.com/install.sh).

## Purpose

One way to send a request to a model and read its answer, whichever provider runs it. Code asks `LlmProviderResolver` for a provider and sends an `LlmRequest`; which backend answers is configuration.

## The agent layer moved

The planner, skills, personas and conversations are now `semitexa/assistant` (`Semitexa\Assistant\...`). For one release semitexa/llm requires semitexa/assistant, so a project that updates gets it, and the old `Semitexa\Llm\...` names still load as aliases of the new classes. Switch your imports: the aliases do not serve container injection by type, and the next release removes them together with this require.

## Key features

- Providers: `LocalOllamaProvider`, `RemoteOllamaProvider`, `GeminiProvider`, `AnthropicProvider`, `ScriptedProvider` (tests), selected by `LlmProviderResolver`
- `FailoverProvider` and `LlmProviderHealth`: the next provider when one fails
- Console: `prompt:eval` (send a prompt to the configured model)

## Configuration

`LLM_BACKEND` selects the provider: `local` (default), `remote_ollama`, `gemini` or `anthropic`. An unset or unknown value falls back to `local`. Code that runs one feature on a different provider than the rest names it: `$resolver->provider(LlmBackend::Anthropic)`.

| Backend | Keys (defaults) |
|---|---|
| `local` | `LLM_BASE_URL` (`http://127.0.0.1:11434`), `LLM_MODEL` (`gemma3:4b`), `LLM_TIMEOUT` (60), `LLM_RETRIES` (1), `LLM_CONNECT_TIMEOUT` (5) |
| `remote_ollama` | `LLM_REMOTE_OLLAMA_URL` (required), `LLM_REMOTE_OLLAMA_MODEL` (`gemma4:e2b`), `LLM_REMOTE_OLLAMA_TIMEOUT` (120), `LLM_REMOTE_OLLAMA_RETRIES` (2), `LLM_REMOTE_OLLAMA_CONNECT_TIMEOUT` (5) |
| `gemini` | `GEMINI_API_KEY` (a Gemini API key from Google AI Studio), `GEMINI_MODEL` (`gemini-2.5-flash`), `GEMINI_BASE_URL`, `GEMINI_TIMEOUT` (120), `GEMINI_RETRIES` (2), `GEMINI_CONNECT_TIMEOUT` (5), `GEMINI_CONTEXT_CACHE` (off) |
| `anthropic` | `ANTHROPIC_API_KEY` (a Claude API key from the Claude Console), `ANTHROPIC_MODEL` (`claude-opus-5-5`), `ANTHROPIC_BASE_URL`, `ANTHROPIC_TIMEOUT` (120), `ANTHROPIC_RETRIES` (2), `ANTHROPIC_CONNECT_TIMEOUT` (5), `ANTHROPIC_MAX_TOKENS` (16000), `ANTHROPIC_EFFORT` (model default) |

`LLM_DECIDER_MODEL` (optional) routes silent classification and tool-picking to a cheaper model on the same provider. It applies to the `LLM_BACKEND` provider only; `LLM_DECIDER_MODEL_<BACKEND>` (e.g. `LLM_DECIDER_MODEL_ANTHROPIC=claude-haiku-5-5`) sets it for one provider and wins over the plain key. Only providers that can switch model honour it (Gemini and Anthropic); on the Ollama backends it is ignored.

Tool declarations are written once, in the Gemini dialect (`parameters` with `OBJECT`/`STRING`… types); `AnthropicProvider` translates them to JSON Schema. `supportsTools()` says whether a backend takes them.

`LLM_PROVIDER=ollama` is not read by this package: it tells `bin/semitexa server:start` to add the `docker-compose.ollama.yml` overlay, which runs an Ollama container in the project stack and points `LLM_BASE_URL` at it (`http://ollama:11434`).

## Stored connections

A key does not have to stand in `.env`. A package that keeps connections somewhere else (a kind of provider, its address, its models, a key, and whose it is) binds `LlmConnectionSourceInterface`, and `LlmProviderResolver` asks it at each use, so a changed key serves the next call in every worker:

1. the site's own connection, when it has one;
2. else the platform's;
3. else `.env`, as above.

A site with a connection of its own is served by it alone, on every route and for every backend asked for by name. When its key is refused, the caller gets that error: nothing moves to the platform's key by itself. `LLM_ROUTE_*` and `LLM_FALLBACK` count for the platform's connection as they do for `.env`.

- `$resolver->check($connection)` asks the provider about the key and each of the models before a connection is kept: null, or an `LlmConnectionRefusal` with the kind of refusal. One free request for a model. It cannot tell what is left on the account.
- `$resolver->types()` names the kinds a connection can be made to: `gemini`, `anthropic`, `remote_ollama`.
- The key is in no dump, export or JSON of an `LlmConnection`, and it is taken out of any failure that quotes it, also where a service shows only its ends (`sk-...wxyz`).
- What a worker remembers (a model set aside after a failure, Gemini's cached prefixes) is kept for each connection by itself.

Docs: https://semitexa.com/docs/llm/providers

