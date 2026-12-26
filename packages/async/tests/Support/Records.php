<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Override;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

final class Records extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    public int $attempts = 0;

    /** @return list<array{level: string, message: string, context: array<array-key, mixed>}> */
    public function warnings(): array
    {
        return array_values(array_filter($this->records, static fn(array $record): bool => $record['level'] === 'warning'));
    }

    public function __construct(private readonly bool $throws = false) {}

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        ++$this->attempts;

        if ($this->throws) {
            throw new RuntimeException('The logger failed.');
        }

        $this->records[] = ['level' => is_string($level) ? $level : get_debug_type($level), 'message' => (string) $message, 'context' => $context];
    }
}
