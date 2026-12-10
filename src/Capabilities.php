<?php

declare(strict_types=1);

namespace Semitexa\Llm;

use Semitexa\Core\Attribute\Capability;

/**
 * What this package offers, for the capability catalog. The agent layer that
 * used to be described here moved to semitexa/assistant.
 */
#[Capability(
    id: 'llm.providers',
    summary: 'One way to send a request to a language model and read its answer, whichever provider runs it: a local or remote Ollama, Gemini or Anthropic, with failover between them.',
    useWhen: 'The application needs a model to write, summarise or classify text, and should not care which provider answers.',
    avoidWhen: 'The model should pick and call the project\'s tools for a user; that is semitexa/assistant, which builds on this.',
    replaces: [
        'a provider SDK called directly from a handler, with its keys and retries inline',
        'a hand-written switch over providers with no fallback when one is down',
    ],
    seeAlso: 'semitexa/assistant',
)]
final class Capabilities
{
}
