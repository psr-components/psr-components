<?php

declare(strict_types=1);

namespace PsrComponents\Log;

use PsrComponents\Log\Exceptions\InvalidLogLevel;

enum LogLevel: string
{
    case Emergency = 'emergency';
    case Alert = 'alert';
    case Critical = 'critical';
    case Error = 'error';
    case Warning = 'warning';
    case Notice = 'notice';
    case Info = 'info';
    case Debug = 'debug';

    /** @psalm-capabilities read-props */
    public static function parse(mixed $level): self
    {
        if ($level instanceof self) {
            return $level;
        }

        if (!is_string($level)) {
            throw new InvalidLogLevel(get_debug_type($level));
        }

        return self::tryFrom($level) ?? throw new InvalidLogLevel($level);
    }

    public function severity(): int
    {
        return match ($this) {
            self::Emergency => 0,
            self::Alert => 1,
            self::Critical => 2,
            self::Error => 3,
            self::Warning => 4,
            self::Notice => 5,
            self::Info => 6,
            self::Debug => 7,
        };
    }
}
