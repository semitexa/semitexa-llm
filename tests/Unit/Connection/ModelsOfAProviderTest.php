<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Connection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Http\Client\HttpTransportKind;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Llm\Application\Service\AnthropicProvider;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Application\Service\LocalOllamaProvider;
use Semitexa\Llm\Application\Service\OpenAiCompatibleProvider;
use Semitexa\Llm\Application\Service\ProviderModels;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmModelList;
use Semitexa\Llm\Tests\Fixtures\Provider\AcmeProvider;

/** What a provider says it has for a key, so that a person chooses a model and need not know its name. */
final class ModelsOfAProviderTest extends TestCase
{
    private const KEY = 'made-up-key-of-a-connection';

    /** @return iterable<string, array{string, string, string, string, list<array{name: string, title: string}>}> provider, address asked, header with the key, its answer, the models */
    public static function lists(): iterable
    {
        yield 'anthropic' => ['anthropic', '/models?limit=1000', 'x-api-key: ' . self::KEY,
            '{"data":[{"type":"model","id":"claude-one","display_name":"Claude One"},{"type":"model","id":"claude-two"}],"has_more":false}',
            [['name' => 'claude-one', 'title' => 'Claude One'], ['name' => 'claude-two', 'title' => '']]];
        yield 'gemini' => ['gemini', '/models?pageSize=1000', 'x-goog-api-key: ' . self::KEY,
            '{"models":[{"name":"models/gemini-one","displayName":"Gemini One","supportedGenerationMethods":["generateContent","countTokens"]},{"name":"models/vectors","supportedGenerationMethods":["embedContent"]},{"name":"tuned/mine"}]}',
            [['name' => 'gemini-one', 'title' => 'Gemini One'], ['name' => 'tuned/mine', 'title' => '']]];
        yield 'a compatible service' => ['openai_compatible', '/models', 'Authorization: Bearer ' . self::KEY,
            '{"object":"list","data":[{"id":"maker/one:free","name":"Maker: One"},{"id":"two","display_name":"Two"}]}',
            [['name' => 'maker/one:free', 'title' => 'Maker: One'], ['name' => 'two', 'title' => 'Two']]];
        yield 'one that answers with nothing but the list' => ['openai_compatible', '/models', 'Authorization: Bearer ' . self::KEY, '[{"id":"one"}]', [['name' => 'one', 'title' => '']]];
        yield 'an Ollama' => ['remote_ollama', '/api/tags', '', '{"models":[{"name":"qwen3:14b","model":"qwen3:14b"}]}', [['name' => 'qwen3:14b', 'title' => '']]];
    }

    /** @param list<array{name: string, title: string}> $models */
    #[Test]
    #[DataProvider('lists')]
    public function it_names_the_models_it_has_for_the_key(string $provider, string $asked, string $header, string $answer, array $models): void
    {
        $http = (new FakeHttpClient())->queue(HttpResponse::make(200, $answer));

        self::assertEquals(new LlmModelList($models), $this->models($provider, $http));

        [$request] = $http->recorded();
        self::assertSame(['GET', 'https://models.test/api' . $asked], [$request->method, $request->url]);
        self::assertStringNotContainsString(self::KEY, $request->url);
        $name = explode(':', $header)[0];
        self::assertSame($header, $header === '' ? implode(',', array_keys($request->headers)) : $name . ': ' . $request->header($name));
    }

    /** @return iterable<string, array{HttpResponse|HttpTransportException, LlmFailure}> */
    public static function failures(): iterable
    {
        yield 'a refused key' => [HttpResponse::make(401, '{"error":{"type":"authentication_error"}}'), LlmFailure::Unauthorized];
        yield 'a service without a list' => [HttpResponse::make(404, 'not found'), LlmFailure::Unconfigured];
        yield 'too many questions' => [HttpResponse::make(429, ''), LlmFailure::RateLimited];
        yield 'a fault of the service' => [HttpResponse::make(503, ''), LlmFailure::ServerError];
        yield 'no answer' => [new HttpTransportException(HttpTransportKind::Timeout, 'GET', 'https://models.test/api', 'timed out'), LlmFailure::Timeout];
        yield 'a page of something else' => [HttpResponse::make(200, '<html>'), LlmFailure::Malformed];
        yield 'an answer without a list' => [HttpResponse::make(200, '{"status":"ok"}'), LlmFailure::Malformed];
        yield 'an answer with nothing in it' => [HttpResponse::make(200, '{}'), LlmFailure::Malformed];
        yield 'an object for its list' => [HttpResponse::make(200, '{"data":{},"models":{}}'), LlmFailure::Malformed];
        yield 'a list that is none' => [HttpResponse::make(200, '{"data":"none","models":"none"}'), LlmFailure::Malformed];
    }

    #[Test]
    #[DataProvider('failures')]
    public function it_says_why_there_is_no_list(HttpResponse|HttpTransportException $answer, LlmFailure $expected): void
    {
        foreach (['anthropic', 'gemini', 'openai_compatible', 'remote_ollama'] as $provider) {
            self::assertEquals(new LlmModelList([], $expected), $this->models($provider, (new FakeHttpClient())->queue($answer)), $provider);
        }
    }

    #[Test]
    public function without_a_key_or_an_address_nobody_is_asked(): void
    {
        $http = new FakeHttpClient();
        $nothing = new LlmModelList([], LlmFailure::Unconfigured);

        self::assertEquals([$nothing, $nothing], [$this->models('anthropic', $http, key: null), $this->models('gemini', $http, key: null)]);
        self::assertEquals([$nothing, $nothing], [$this->models('openai_compatible', $http, ''), $this->models('remote_ollama', $http, '')]);
        self::assertSame([], $http->recorded());
    }

    /** A service at an address of somebody's own may answer anything, and the list goes to a page. */
    #[Test]
    public function what_is_no_name_of_a_model_is_left_out(): void
    {
        $long = str_repeat('a', 100);
        $listed = [
            ['id' => 'one'], ['id' => 'one', 'name' => 'Again'], ['id' => $long], ['id' => $long . 'a'], ['id' => ''], ['id' => 'two words'], ['id' => "line\n"], ['id' => 7], ['name' => 'No id'], 'text', null,
            ['id' => 'has-' . self::KEY], ['id' => 'sk-made...tion'], ['id' => 'three', 'name' => 'For ' . self::KEY], ['id' => 'four', 'name' => str_repeat('я', 101)], ['id' => 'five', 'name' => ['x']],
            ['id' => 'six', 'name' => str_repeat('я', 100)], ['id' => 'seven', 'name' => 'seven'], ['id' => '8', 'name' => ' Eight '],
        ];
        $list = $this->models('openai_compatible', (new FakeHttpClient())->queue(HttpResponse::make(200, json_encode(['data' => $listed], JSON_THROW_ON_ERROR))));

        self::assertNull($list?->failure);
        self::assertSame(
            [['one', ''], [$long, ''], ['three', ''], ['four', ''], ['five', ''], ['six', str_repeat('я', 100)], ['seven', ''], ['8', 'Eight']],
            array_map(static fn (array $one): array => [$one['name'], $one['title']], $list->models ?? []),
        );
    }

    /** A provider of another package need not have a list, and one that no package has any more cannot. */
    #[Test]
    public function a_provider_that_gives_no_list_is_not_asked(): void
    {
        $http = new FakeHttpClient();

        self::assertNull($this->models('acme', $http));
        self::assertNull($this->models('local', $http), 'it is reached by its settings alone');
        self::assertEquals(new LlmModelList([], LlmFailure::Unconfigured), $this->models('gone', $http));
        self::assertSame([], $http->recorded());
    }

    private function models(string $provider, HttpClientInterface $http, string $address = 'https://models.test/api/', #[\SensitiveParameter] ?string $key = self::KEY): ?LlmModelList
    {
        $providers = [];
        foreach (['anthropic' => AnthropicProvider::class, 'gemini' => GeminiProvider::class, 'openai_compatible' => OpenAiCompatibleProvider::class, 'remote_ollama' => RemoteOllamaProvider::class, 'local' => LocalOllamaProvider::class, 'acme' => AcmeProvider::class] as $name => $class) {
            $providers[$name] = $this->built($class, $http);
        }
        $models = new ProviderModels();
        new \ReflectionProperty($models, 'providers')->setValue($models, LlmProviderRegistry::of($providers));

        return $models->of($provider, $address, $key);
    }

    /** @param class-string<LlmProviderInterface> $class */
    private function built(string $class, HttpClientInterface $http): LlmProviderInterface
    {
        $provider = new $class();
        foreach (['http' => $http, 'baseUrl' => 'https://settings.test', 'model' => 'of-settings', 'apiKey' => 'made-up-key-of-the-settings', 'connectTimeout' => 5, 'timeout' => 5] as $name => $value) {
            if (property_exists($provider, $name)) {
                new \ReflectionProperty($provider, $name)->setValue($provider, $value);
            }
        }

        return $provider;
    }
}
