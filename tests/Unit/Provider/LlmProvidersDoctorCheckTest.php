<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProvidersDoctorCheck;
use Semitexa\Llm\Tests\Fixtures\Provider\AcmeProvider;
use Semitexa\Llm\Tests\Fixtures\Provider\AnotherAcme;
use Semitexa\Llm\Tests\Fixtures\Provider\DeclaredProviders;

/** `system:doctor` says what is wrong with the model providers before a chat does. */
final class LlmProvidersDoctorCheckTest extends TestCase
{
    private string|false $setting;

    protected function setUp(): void
    {
        $this->setting = getenv('LLM_BACKEND');
    }

    protected function tearDown(): void
    {
        putenv($this->setting === false ? 'LLM_BACKEND' : 'LLM_BACKEND=' . $this->setting);
    }

    /** @param list<string> $declared */
    #[Test]
    #[DataProvider('states')]
    public function it_says_who_can_be_asked(string $setting, array $declared, string $status, string $said): void
    {
        putenv('LLM_BACKEND=' . $setting);
        $result = LlmProvidersDoctorCheck::verdict((new DeclaredProviders(array_fill_keys($declared, null), inContainer: false))->registry);

        self::assertSame([$status, $said], [$result->status->value, $result->message]);
    }

    /** @return iterable<string, array{string, list<string>, string, string}> */
    public static function states(): iterable
    {
        yield 'no setting' => ['', [GeminiProvider::class, AcmeProvider::class], 'pass', 'The model providers there are: acme, gemini.'];
        yield 'a setting that names one' => ['acme', [GeminiProvider::class, AcmeProvider::class], 'pass', 'The model providers there are: acme, gemini.'];
        yield 'a setting in another case' => ['Gemini', [GeminiProvider::class], 'warn', 'LLM_BACKEND is "Gemini", and no installed package has a model provider of this name: local is asked instead.'];
        yield 'a setting that names nobody' => ['mistral', [GeminiProvider::class], 'warn', 'LLM_BACKEND is "mistral", and no installed package has a model provider of this name: local is asked instead.'];
        yield 'a name two claim, and the setting names it' => ['acme', [AcmeProvider::class, AnotherAcme::class], 'fail', 'More than one class is the model provider "acme", so none of them is asked: ' . AcmeProvider::class . ', ' . AnotherAcme::class . '.'];
        yield 'two faults, each a sentence' => ['', [AcmeProvider::class, AnotherAcme::class, 'Semitexa\Nowhere\Gone'], 'fail', 'Semitexa\Nowhere\Gone cannot be a model provider: it cannot be loaded. More than one class is the model provider "acme", so none of them is asked: ' . AcmeProvider::class . ', ' . AnotherAcme::class . '.'];
    }

    /** The console builds a check itself, without the container. */
    #[Test]
    public function it_finds_the_providers_by_itself(): void
    {
        putenv('LLM_BACKEND=');

        $result = (new LlmProvidersDoctorCheck())->run();
        self::assertSame('pass', $result->status->value);
        self::assertStringStartsWith('The model providers there are: anthropic, gemini, ', $result->message);
    }

    #[Test]
    public function that_nobody_could_be_looked_for_is_a_fault(): void
    {
        $declared = new DeclaredProviders([AcmeProvider::class => null], inContainer: false);
        $declared->fails = 'no such directory';
        $result = LlmProvidersDoctorCheck::verdict($declared->registry);

        self::assertSame(['fail', 'The model providers could not be looked for: no such directory'], [$result->status->value, $result->message]);
    }
}
