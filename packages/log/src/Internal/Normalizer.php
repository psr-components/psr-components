<?php

declare(strict_types=1);

namespace PsrComponents\Log\Internal;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use stdClass;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * @internal
 */
final class Normalizer
{
    private const int MAX_DEPTH = 8;

    /** @param array<array-key, mixed> $context */
    public static function context(array $context): stdClass
    {
        return (object) array_map(static fn(mixed $item): mixed => self::normalize($item, 1), $context);
    }

    public static function normalize(mixed $value, int $depth = 0): mixed
    {
        return match (true) {
            is_array($value) => $depth >= self::MAX_DEPTH ? '[...]' : array_map(static fn(mixed $item): mixed => self::normalize($item, $depth + 1), $value),
            is_float($value) && !is_finite($value) => is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF'),
            is_scalar($value), $value === null => $value,
            $value instanceof Throwable => [
                'class' => $value::class,
                'message' => $value->getMessage(),
                'code' => $value->getCode(),
                'file' => $value->getFile(),
                'line' => $value->getLine(),
            ],
            $value instanceof JsonSerializable => $depth >= self::MAX_DEPTH ? '[...]' : self::serialize($value, $depth),
            $value instanceof DateTimeInterface => $value->format('Y-m-d\TH:i:s.uP'),
            $value instanceof Stringable => Interpolator::text($value) ?? '[object ' . $value::class . ']',
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            is_object($value) => '[object ' . $value::class . ']',
            default => '[' . get_debug_type($value) . ']',
        };
    }

    private static function serialize(JsonSerializable $value, int $depth): mixed
    {
        try {
            return self::normalize($value->jsonSerialize(), $depth + 1);
        } catch (Throwable) {
            return '[object ' . $value::class . ']';
        }
    }
}
