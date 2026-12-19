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
        $rels = [];

        foreach ($link->getRels() as $rel) {
            $rels[Rules::canonical($rel)] = true;
        }

        ksort($rels, SORT_STRING);
        $attributes = [];

        foreach ($link->getAttributes() as $name => $value) {
            $values = self::values($value);

            if ($values !== []) {
                $attributes[strtolower((string) $name)] = \count($values) === 1 ? $values[0] : $values;
            }
        }

        ksort($attributes, SORT_STRING);

        return serialize([Uri::encode($link->getHref()), array_keys($rels), $attributes]);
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

    public static function text(mixed $value): string|true|null
    {
        return match (true) {
            $value === true => true,
            $value === false, $value === null => null,
            \is_string($value) => $value,
            \is_int($value), \is_float($value), $value instanceof Stringable => (string) $value,
            default => '<' . get_debug_type($value) . '>',
        };
    }
}
