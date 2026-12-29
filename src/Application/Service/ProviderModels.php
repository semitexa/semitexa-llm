<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Llm\Application\Service\Connection\UnavailableProvider;
use Semitexa\Llm\Domain\Contract\ListsModelsInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Llm\Domain\Model\LlmModelList;

/** Which models a provider has for a key, for a person to choose from before there is a connection. */
#[AsService]
final class ProviderModels
{
    #[InjectAsReadonly]
    protected LlmProviderRegistry $providers;

    /**
     * Null for a provider that gives no list. The question takes the key to $address ('' = the provider's own): whoever
     * lets a person name one decides first whether the key may go there, as with {@see LlmProviderResolver::check()}.
     */
    public function of(string $name, string $address, #[\SensitiveParameter] ?string $key): ?LlmModelList
    {
        $provider = $this->providers->get($name);
        if (!$provider instanceof SupportsConnectionsInterface) {
            // One that is reached by its settings alone is not asked with their key.
            return $provider instanceof UnavailableProvider ? new LlmModelList([], LlmFailure::Unconfigured) : null;
        }
        // A connection names a model; this one is asked for none.
        $connected = $provider->withConnection(new LlmConnection('', $name, '', ['-'], $address, $key));

        return $connected instanceof ListsModelsInterface ? $connected->models() : null;
    }
}
