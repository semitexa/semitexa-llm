# Changelog

Changes to `semitexa/llm` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.30.0435 — 2026-12-30

### Security
- The list of providers that `.env` names hides an address whole when a part after its host has an `@` written as `%40`, as it did for a plain `@`. Such an address could show a part of a password to whoever may see the list.

### Added
- The service `ProviderModels` (inject it) has `of($name, $address, $key)`: it asks a provider which models it has for a key, so a person can choose one and need not know its name. Anthropic, Gemini, Ollama and services compatible with OpenAI answer. It is one free request, and it does not prove that the key is good. The key goes to the address you give.
- A provider of your own that takes connections (`SupportsConnectionsInterface`) can give its list of models too: implement `ListsModelsInterface`. One without it works as before.

### Fixed
- A model set aside for a refusal (no credit, a refused key, a used up daily quota) is asked again when every model that was ready has failed. Before, the failure of the reserve was the whole answer, though the account may have been paid meanwhile. A model that answers is used first again. One set aside because it gave no answer is not waited for again.
- A limit of a minute (status 429) is no longer taken for a used up daily quota, or for spent money, because the error quotes a word such as "daily" from the request. The model was set aside for everybody. The service's own error fields decide now. A service that says "daily" only in its message is asked again with the next call.
