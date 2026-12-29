<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Fixtures\Provider;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Llm\Application\Service\Connection\UsesConnection;
use Semitexa\Llm\Application\Service\Http\ProviderHttp;
use Semitexa\Llm\Attribute\AsLlmProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/** A provider as a package outside of semitexa/llm writes one. */
#[AsLlmProvider('acme')]
final class AcmeProvider implements LlmProviderInterface, SupportsConnectionsInterface, SupportsToolCallingInterface
{
    use UsesConnection;

    #[Config(env: 'ACME_URL', default: 'https://api.acme.test/llm/v2')]
    protected string $baseUrl;

    #[Config(env: 'ACME_MODEL', default: 'medium')]
    protected string $model;

    #[Config(env: 'ACME_API_KEY', default: '')]
    protected string $apiKey;

    #[InjectAsReadonly]
    protected HttpClientInterface $http;

    public static function type(): LlmProviderType
    {
        return new LlmProviderType('acme', 'Acme AI', 'https://api.acme.test/llm/v2', 'medium', needsKey: true);
    }

    public function name(): string
    {
        return 'acme';
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function model(): string
    {
        return $this->model;
    }

    /** For a route or a decider that names a model. */
    public function withModel(string $model): self
    {
        if (!$this->mayAsk($model)) {
            return $this;
        }
        $c = clone $this;
        $c->model = $model;

        return $c;
    }

    public function refusal(?string $model = null): ?LlmFailure
    {
        return ProviderHttp::probe($this->http, $this->baseUrl . '/models/' . rawurlencode($model ?? $this->model), $this->headers(), 'id')['failure'];
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        $answer = ProviderHttp::post($this->http, $this->baseUrl . '/answers', $this->headers(), (string) json_encode(['model' => $this->model, 'text' => $request->userMessage]), 60, 5, 0);
        $response = $answer['status'] === 200
            ? new LlmResponse($answer['body'], true)
            : LlmResponse::failed($answer['error'] !== '' ? $answer['error'] : $answer['body'], $answer['failure'] ?? LlmFailure::fromHttp($answer['status'], '', $answer['body']));

        return ProviderHttp::errorWithoutKey($response, $this->key());
    }

    private function key(): string
    {
        return $this->keyOr($this->apiKey);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->key()];
    }
}
