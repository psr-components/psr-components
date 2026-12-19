<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

use Psr\Link\LinkInterface;
use PsrComponents\Link\Exceptions\InvalidLink;
use PsrComponents\Link\Exceptions\UnserializableLink;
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
        $checked = self::checked($link);

        if ($checked->isTemplated() || ($checked !== $link && $link->isTemplated())) {
            throw new UnserializableLink($link, 'It is a URI template. Expand the template first.');
        }

        $rels = $checked->getRels();

        if ($rels === []) {
            throw new UnserializableLink($link, 'It has no relation. Add one with withRel().');
        }

        $value = '<' . Uri::encode($checked->getHref()) . '>; rel="' . addcslashes(implode(' ', $rels), '\\') . '"';

        $attributes = $checked->getAttributes();
        $extended = [];

        foreach ($attributes as $name => $attribute) {
            if (!\is_array($attribute)) {
                if (\is_string($attribute) && preg_match('/[^\t\x20-\x7e]/', $attribute) === 1) {
                    $extended[strtolower((string) $name)] = true;
                }

                continue;
            }

            foreach ($attribute as $item) {
                if (\is_string($item) && preg_match('/[^\t\x20-\x7e]/', $item) === 1) {
                    $extended[strtolower((string) $name)] = true;

                    break;
                }
            }
        }

        foreach ($attributes as $name => $attribute) {
            $name = (string) $name;
            $encoded = $extended !== [] && isset($extended[strtolower($name)]);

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
        if ($link instanceof Link) {
            return $link;
        }

        /** @var array<array-key, string|Stringable|int|float|bool|list<string|Stringable|int|float|bool>> $attributes */
        $attributes = $link->getAttributes();

        try {
            return new Link($link->getHref(), array_values($link->getRels()), $attributes);
        } catch (InvalidLink $invalid) {
            throw new UnserializableLink($link, $invalid->reason);
        }
    }
}
