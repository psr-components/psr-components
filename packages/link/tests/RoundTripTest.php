<?php

declare(strict_types=1);

use PsrComponents\Link\Internal\Normal;
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;
use Random\Engine\Mt19937;
use Random\Randomizer;

function seeded(): Randomizer
{
    static $random = new Randomizer(new Mt19937(1));

    return $random;
}

function pick(array $items): mixed
{
    return $items[seeded()->getInt(0, count($items) - 1)];
}

function randomText(string $alphabet, int $max): string
{
    $characters = mb_str_split($alphabet);
    $text = '';

    for ($length = seeded()->getInt(0, $max); $length > 0; $length--) {
        $text .= pick($characters);
    }

    return $text;
}

function randomLink(): Link
{
    $rels = [];

    for ($count = seeded()->getInt(1, 3); $count > 0; $count--) {
        $rels[] = pick(['next', 'Prev', 'LAST', 'item', 'https://example.com/Rel', 'a\\b', 'x/y', 'é']);
    }

    $attributes = [];

    for ($count = seeded()->getInt(0, 4); $count > 0; $count--) {
        $name = pick(['title', 'Title', 'type', 'TYPE', 'hreflang', 'crossorigin', 'media', 'x-custom', 'anchor']);
        $attributes[$name] = match (seeded()->getInt(0, 6)) {
            0 => seeded()->getInt(-5, 500),
            1 => seeded()->getInt(0, 100) / 8,
            2 => true,
            3 => false,
            4 => [randomText('abc é"\\,;', 6), seeded()->getInt(0, 9), true, false],
            default => randomText("abcXYZ09 é€\"\\,;=<>/\t\x01'*", 12),
        };
    }

    return new Link(randomText("abc/?#:@!$&'()*+,;=%41 é{<>\"\\^`|", 20), $rels, $attributes);
}

it('round-trips random links', function (): void {
    for ($round = 0; $round < 500; $round++) {
        $links = [];

        for ($count = seeded()->getInt(1, 3); $count > 0; $count--) {
            $links[] = randomLink();
        }

        $written = (string) new Links(...$links);
        $parsed = Links::from($written)->getLinks();

        expect(array_map(Normal::of(...), $parsed))->toBe(array_map(Normal::of(...), $links), $written);
    }
});
