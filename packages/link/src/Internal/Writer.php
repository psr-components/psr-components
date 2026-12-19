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

        if ($link->isTemplated() || $checked->isTemplated()) {
            throw new UnserializableLink($link, 'It is a URI template. Expand the template first.');
        }

        $rels = $checked->getRels();

        if ($rels === []) {
            throw new UnserializableLink($link, 'It has no relation. Add one with withRel().');
        }

        $value = '<' . Uri::encode($checked->getHref()) . '>; rel="' . addcslashes(implode(' ', $rels), '"\\') . '"';

        foreach ($checked->getAttributes() as $name => $attribute) {
            $items = \is_array($attribute) ? $attribute : [$attribute];
            $extended = false;

            foreach ($items as $item) {
                if (\is_string($item) && preg_match('/[^\t\x20-\x7e]/', $item) === 1) {
                    $extended = true;
                }
            }

            foreach ($items as $item) {
                if ($item === true) {
                    $value .= '; ' . $name;
                } elseif ($item !== false) {
                    $value .= '; ' . self::parameter($name, (string) $item, $extended);
                }
            }
        }

        return $value;
    }

    private static function parameter(string $name, string $text, bool $extended): string
    {
        if ($extended) {
            return $name . "*=UTF-8''" . rawurlencode($text);
        }

        if ($text !== '' && strspn($text, Rules::TOKEN) === \strlen($text)) {
            return $name . '=' . $text;
        }

        return $name . '="' . addcslashes($text, '"\\') . '"';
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
