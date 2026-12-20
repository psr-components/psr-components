<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use DateTimeImmutable;
use PsrComponents\Http\Client\Exceptions\InvalidOption;

/**
 * @internal
 */
final class Seconds
{
    public static function positive(string $option, float $value, string $example): float
    {
        if (!is_finite($value)) {
            throw new InvalidOption($option, sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as %s', var_export($value, true), $example));
        }

        if ($value <= 0) {
            throw new InvalidOption($option, sprintf('must be greater than 0; got %s. Pass a number of seconds, such as %s', $value, $example));
        }

        return $value;
    }

    public static function after(DateTimeImmutable $time, float $seconds): DateTimeImmutable
    {
        return $time->modify(sprintf('+%d microseconds', (int) round($seconds * 1_000_000.0)));
    }
}
