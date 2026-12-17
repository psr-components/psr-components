<?php

declare(strict_types=1);

namespace PsrComponents\Log;

use Override;
use Psr\Log\LoggerInterface;
use PsrComponents\Log\Internal\LevelMethods;
use Stringable;

/** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
final class NullLogger implements LoggerInterface
{
    use LevelMethods;

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        LogLevel::parse($level);
    }
}
