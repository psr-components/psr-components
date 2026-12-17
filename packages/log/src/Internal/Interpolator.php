<?php

declare(strict_types=1);

namespace PsrComponents\Log\Internal;

use BackedEnum;
use DateTimeInterface;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * @internal
 */
final class Interpolator
{
    /** @param array<array-key, mixed> $context */
    public static function interpolate(string $template, array $context): string
    {
        if ($context === [] || !str_contains($template, '{')) {
            return $template;
        }

        return preg_replace_callback(
            '/\{([A-Za-z0-9_.]+)\}/',
            static fn(array $match): string => array_key_exists($match[1], $context) ? self::text($context[$match[1]]) ?? $match[0] : $match[0],
            $template,
        ) ?? $template;
    }

    public static function text(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => '',
            $value instanceof Throwable => $value::class . ': ' . $value->getMessage(),
            $value instanceof Stringable => self::cast($value),
            $value instanceof DateTimeInterface => $value->format('Y-m-d\TH:i:s.uP'),
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            default => null,
        };
    }

    private static function cast(Stringable $value): ?string
    {
        try {
            return (string) $value;
        } catch (Throwable) {
            return null;
        }
    }
}
