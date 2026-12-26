<?php

declare(strict_types=1);

namespace Semitexa\Llm\Tests\Fixtures;

use Semitexa\Core\Log\LoggerInterface;

/** Keeps what is logged, for a test to look at. */
final class CollectedLog implements LoggerInterface
{
    /** @var list<array{string, string, array<string, mixed>}> level, message, context */
    public array $entries = [];

    public function error(string $message, array $context = []): void { $this->entries[] = ['error', $message, $context]; }
    public function critical(string $message, array $context = []): void { $this->entries[] = ['critical', $message, $context]; }
    public function warning(string $message, array $context = []): void { $this->entries[] = ['warning', $message, $context]; }
    public function info(string $message, array $context = []): void { $this->entries[] = ['info', $message, $context]; }
    public function notice(string $message, array $context = []): void { $this->entries[] = ['notice', $message, $context]; }
    public function debug(string $message, array $context = []): void { $this->entries[] = ['debug', $message, $context]; }
}
