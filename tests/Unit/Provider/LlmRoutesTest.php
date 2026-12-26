<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Unit\Provider;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Llm\Application\Service\LlmRoutes;
use Semitexa\Llm\Attribute\AsksLlmRoute;

#[AsksLlmRoute('chat', title: 'another text for the chat')]
#[AsksLlmRoute('posts', title: 'Social posts')]
#[AsksLlmRoute('letters', title: 'Answers to letters')]
final class RoutesFixtureWritesPosts
{
}

#[AsksLlmRoute('chat', title: 'chat in the console')]
final class RoutesFixtureChats
{
}

/** What a person can choose a model for: the routes the installed code asks by. */
final class LlmRoutesTest extends TestCase
{
    #[Test]
    public function every_route_some_code_asks_by_is_there_once_in_the_order_of_its_text(): void
    {
        $asked = 0;
        $routes = $this->routes(static function () use (&$asked): array {
            $asked++;

            return [RoutesFixtureWritesPosts::class, RoutesFixtureChats::class];
        });

        self::assertSame(['letters' => 'Answers to letters', 'chat' => 'chat in the console', 'posts' => 'Social posts'], $routes->titles());
        self::assertCount(3, $routes->titles());
        self::assertSame(1, $asked, 'the classes do not change while a worker runs');
    }

    /** A worker told to leave stops looking half way: that is not "there are none", and not for good. */
    #[Test]
    public function classes_that_could_not_be_looked_for_are_looked_for_again(): void
    {
        $asked = 0;
        $routes = $this->routes(static function () use (&$asked): array {
            return $asked++ === 0 ? throw new \RuntimeException('leaving') : [RoutesFixtureChats::class];
        });

        self::assertSame([[], ['chat' => 'chat in the console']], [$routes->titles(), $routes->titles()]);
    }

    /** @param \Closure(): list<class-string> $classes */
    private function routes(\Closure $classes): LlmRoutes
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturnCallback(static fn (string $attribute): array => $attribute === AsksLlmRoute::class ? $classes() : []);
        $routes = new LlmRoutes();
        (new \ReflectionProperty($routes, 'discovery'))->setValue($routes, $discovery);

        return $routes;
    }
}
