<?php

declare(strict_types=1);

namespace Semitexa\Llm\Attribute;

use Attribute;
use Semitexa\Core\Attribute\ImpliesService;

/**
 * Adds a model provider under the name the settings know it by:
 *
 *     #[AsLlmProvider('acme')]
 *     final class AcmeProvider implements LlmProviderInterface { ... }
 *
 * `LLM_BACKEND=acme` asks it from then on, a route may name it (`LLM_ROUTE_CHAT=acme:large,gemini`), and code does
 * with `$resolver->provider('acme')`. One that also implements SupportsConnectionsInterface can be connected to with
 * an address and a key of the connection's own; its type() then says the same name, and it sends the key the
 * connection has, never its own setting's (UsesConnection::keyOr()).
 *
 * The class is a container service by this attribute alone, and is found in the namespaces `App\` and `Semitexa\`, as
 * every class the framework looks for. A name is a lower-case letter, then lower-case letters, digits and `_`, at most
 * 32 in all, and belongs to one class: when two claim it, neither is asked, one that comes with semitexa/llm included.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsLlmProvider implements ImpliesService
{
    public function __construct(public string $name) {}
}
