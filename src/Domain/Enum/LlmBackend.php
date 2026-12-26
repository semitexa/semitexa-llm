<?php

declare(strict_types=1);

namespace Semitexa\Llm\Domain\Enum;

/** The model providers that come with this package. Another package adds its own (AsLlmProvider), known by name. */
enum LlmBackend: string
{
    case Local = 'local';
    case RemoteOllama = 'remote_ollama';
    case Gemini = 'gemini';
    case Anthropic = 'anthropic';
}
