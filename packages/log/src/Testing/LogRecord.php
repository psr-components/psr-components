<?php

declare(strict_types=1);

namespace PsrComponents\Log\Testing;

use DateTimeImmutable;
use PsrComponents\Log\LogLevel;

final readonly class LogRecord
{
    /** @param array<array-key, mixed> $context */
    public function __construct(
        public LogLevel $level,
        public string $template,
        public array $context,
        public string $message,
        public DateTimeImmutable $time,
    ) {}
}
