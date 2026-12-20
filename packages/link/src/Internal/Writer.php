<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

use Psr\Link\LinkInterface;
use PsrComponents\Link\Exceptions\InvalidLink;
use PsrComponents\Link\Exceptions\LinkNotWritable;
use PsrComponents\Link\Link;
use Stringable;

/**
 * @internal
 */
final class Writer
{
    /**
     * @param list<LinkInterface> $links
     */
    public static function write(array $links): string
    {
        $values = [];

        foreach ($links as $link) {
            $values[] = self::link($link);
        }

        return implode(', ', $values);
    }

    private static function link(LinkInterface $link): string
    {
        $checked = $link instanceof Link ? $link : self::checked($link);

        if ($checked->isTemplated() || ($checked !== $link && $link->isTemplated())) {
            throw new LinkNotWritable($link, 'It is a URI template. Expand the template first.');
        }

        $rels = $checked->getRels();

        if ($rels === []) {
            throw new LinkNotWritable($link, 'It has no relation. Add one with withRel().');
        }

        $href = $checked->getHref();
        $value = '<' . (preg_match(Uri::UNSAFE, $href) !== 1 ? $href : Uri::encode($href)) . '>; rel="' . addcslashes(implode(' ', $rels), '\\') . '"';
        $attributes = $checked->getAttributes();

        if ($attributes === []) {
            return $value;
        }

        $strings = '';

        foreach ($attributes as $attribute) {
            if (\is_string($attribute)) {
                $strings .= $attribute;
            } elseif (\is_array($attribute)) {
                foreach ($attribute as $item) {
                    if (\is_string($item)) {
                        $strings .= $item;
                    }
                }
            }
        }

        $extended = preg_match('/[^\t\x20-\x7e]/', $strings) === 1 ? self::extended($attributes) : [];

        foreach ($attributes as $name => $attribute) {
            $name = (string) $name;

            if ($extended === [] && \is_string($attribute)) {
                $value .= '; ' . $name . '="' . addcslashes($attribute, '"\\') . '"';

                continue;
            }

            $encoded = isset($extended[strtolower($name)]);

            if (!\is_array($attribute)) {
                $value .= self::parameter($name, $attribute, $encoded);

                continue;
            }

            foreach ($attribute as $item) {
                $value .= self::parameter($name, $item, $encoded);
            }
        }

        return $value;
    }

    /**
     * @param array<array-key, string|int|float|bool|list<string|int|float|bool>> $attributes
     *
     * @return array<string, true>
     */
    private static function extended(array $attributes): array
    {
        $extended = [];

        foreach ($attributes as $name => $attribute) {
            foreach (\is_array($attribute) ? $attribute : [$attribute] as $item) {
                if (\is_string($item) && preg_match('/[^\t\x20-\x7e]/', $item) === 1) {
                    $extended[strtolower((string) $name)] = true;

                    break;
                }
            }
        }

        return $extended;
    }

    private static function parameter(string $name, string|int|float|bool $item, bool $extended): string
    {
        if (\is_bool($item)) {
            return $item ? '; ' . $name : '';
        }

        if ($extended) {
            return '; ' . $name . "*=UTF-8''" . rawurlencode((string) $item);
        }

        if (\is_string($item)) {
            return '; ' . $name . '="' . addcslashes($item, '"\\') . '"';
        }

        return \sprintf('; %s=%s', $name, $item);
    }

    private static function checked(LinkInterface $link): Link
    {
        /** @var array<array-key, string|Stringable|int|float|bool|list<string|Stringable|int|float|bool>> $attributes */
        $attributes = $link->getAttributes();

        try {
            return new Link($link->getHref(), array_values($link->getRels()), $attributes);
        } catch (InvalidLink $invalid) {
            throw new LinkNotWritable($link, $invalid->reason);
        }
    }
}
