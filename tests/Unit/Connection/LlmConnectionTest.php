<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Connection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Llm\Domain\Model\LlmConnection;

/** The key of a connection is for the provider that sends it: nothing that prints a connection prints the key. */
final class LlmConnectionTest extends TestCase
{
    private const KEY = 'made-up-key-for-a-test';

    #[Test]
    public function the_key_is_told_by_its_own_method_alone(): void
    {
        self::assertSame([self::KEY, '', ''], [$this->connection(self::KEY)->key(), $this->connection('')->key(), $this->connection(null)->key()]);
    }

    /** A model that was taken off the list serves no route either: the first one does then. */
    #[Test]
    public function a_route_has_none_but_a_model_of_the_connection(): void
    {
        $connection = new LlmConnection('c1', 'gemini', 'Main', ['large', 'small'], routes: ['seo' => 'gone', 'chat' => 'small']);

        self::assertSame(['chat' => 'small'], $connection->routes);
    }

    /** @return iterable<string, array{\Closure(LlmConnection): string}> */
    public static function printers(): iterable
    {
        yield 'var_dump' => [static function (LlmConnection $c): string {
            ob_start();
            var_dump($c);

            return (string) ob_get_clean();
        }];
        yield 'print_r' => [static fn (LlmConnection $c): string => print_r($c, true)];
        yield 'var_export' => [static fn (LlmConnection $c): string => var_export($c, true)];
        yield 'json_encode' => [static fn (LlmConnection $c): string => (string) json_encode($c)];
        yield 'an array of it' => [static fn (LlmConnection $c): string => print_r((array) $c, true)];
        yield 'the trace of a refusal in its constructor' => [static function (): string {
            // Off, a trace holds no arguments at all, and this would show nothing.
            $before = (string) ini_set('zend.exception_ignore_args', '0');
            try {
                // @phpstan-ignore argument.type (a wrong type is the point: the error's trace holds the arguments)
                new LlmConnection('c1', 'gemini', 'Main', ['m'], '', self::KEY, ['not a name']);
            } catch (\TypeError $e) {
                return print_r($e->getTrace()[0]['args'] ?? [], true) . $e;
            } finally {
                ini_set('zend.exception_ignore_args', $before);
            }

            return '';
        }];
    }

    /** @param \Closure(LlmConnection): string $print */
    #[Test]
    #[DataProvider('printers')]
    public function whatever_prints_a_connection_prints_no_key(\Closure $print): void
    {
        $printed = $print($this->connection(self::KEY));

        // The rest is there: a printer that prints nothing would keep any secret.
        self::assertStringContainsString('Main', $printed);
        self::assertStringNotContainsString(self::KEY, $printed);
    }

    #[Test]
    public function it_cannot_be_put_away_with_its_key(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Serialization of 'SensitiveParameterValue' is not allowed");

        serialize($this->connection(self::KEY));
    }

    #[Test]
    public function its_mark_is_its_own_and_changes_with_it(): void
    {
        $marks = [
            $this->connection(self::KEY)->mark(),
            $this->connection(self::KEY, revision: '2')->mark(),
            $this->connection(self::KEY, id: 'c2')->mark(),
            new LlmConnection('c1', 'gemini', 'Main', ['m'], owner: 'site', revision: '1')->mark(),
            $this->connection(self::KEY, id: '', revision: '')->mark(),
        ];

        self::assertSame(['c1/1', 'c1/2', 'c2/1', 'c1/1@site', '/'], $marks);
    }

    /** What is remembered of the one that failed would be held against the one that came in its place. */
    #[Test]
    public function no_two_connections_have_one_mark(): void
    {
        $parts = ['a', 'a/b', 'a.b', 'a@b', 'a%2Fb', 'b', 'b/a', ''];
        $marks = [];
        foreach ($parts as $id) {
            foreach ($parts as $revision) {
                foreach ([null, ...$parts] as $owner) {
                    $marks[] = new LlmConnection($id, 'gemini', 'Main', ['m'], owner: $owner, revision: $revision)->mark();
                }
            }
        }

        self::assertCount(576, array_unique($marks));
    }

    /** Nothing could be asked of it, and a check of it would find nothing wrong. */
    #[Test]
    public function it_names_a_model(): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException('A connection to a model provider names at least one model.'));

        new LlmConnection('c1', 'gemini', 'Main', []);
    }

    private function connection(#[\SensitiveParameter] ?string $key, string $id = 'c1', string $revision = '1'): LlmConnection
    {
        return new LlmConnection($id, 'gemini', 'Main', ['gemini-2.5-flash'], key: $key, revision: $revision);
    }
}
