<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

use Psr\Link\LinkInterface;
use Stringable;

/**
 * @internal
 */
final class Normal
{
    public static function of(LinkInterface $link): string
    {
        $rels = array_values(array_unique(array_map(Rules::canonical(...), $link->getRels())));
        sort($rels, SORT_STRING);
        $attributes = [];

        foreach ($link->getAttributes() as $name => $value) {
            foreach (self::values($value) as $one) {
                $attributes[strtolower((string) $name)][] = $one;
            }
        }

        ksort($attributes, SORT_STRING);

        foreach ($attributes as $name => $values) {
            if (\count($values) === 1) {
                $attributes[$name] = $values[0];
            }
        }

        return serialize([Uri::encode($link->getHref()), $rels, $attributes]);
    }

    /**
     * @return list<string|true>
     */
    public static function values(mixed $value): array
    {
        $values = [];

        foreach (\is_array($value) ? $value : [$value] as $item) {
            $text = self::text($item);

            if ($text !== null) {
                $values[] = $text;
            }
        }

        return $values;
    }

    public static function float(float $value): string
    {
        return is_nan($value) ? 'NAN' : (string) $value;
    }

    public static function text(mixed $value): string|true|null
    {
        return match (true) {
            $value === true => true,
            $value === false, $value === null => null,
            \is_string($value) => $value,
            \is_float($value) => self::float($value),
            \is_int($value), $value instanceof Stringable => (string) $value,
            default => '<' . get_debug_type($value) . '>',
        };
    }
}
