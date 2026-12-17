<?php

declare(strict_types=1);

namespace PsrComponents\Log\Internal;

use Override;
use PsrComponents\Log\LogLevel;
use Stringable;

/**
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time
 */
trait LevelMethods
{
    /** @param array<array-key, mixed> $context */
    #[Override]
    public function emergency(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Emergency, $message, $context);
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function alert(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Alert, $message, $context);
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Critical, $message, $context);
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function error(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Error, $message, $context);
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Warning, $message, $context);
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function notice(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Notice, $message, $context);
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function info(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Info, $message, $context);
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Debug, $message, $context);
    }
}
