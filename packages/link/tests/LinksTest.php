<?php

declare(strict_types=1);

use PsrComponents\Link\Internal\Normal;
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;
use PsrComponents\Link\Tests\Fixtures\ForeignLink;

it('evolves immutably and keeps order', function (): void {
    $first = new Link('/1', 'next');
    $second = new Link('/2', 'last');
    $links = new Links($first);
    $more = $links->withLink($second);

    expect($links->getLinks())->toBe([$first])
        ->and($more->getLinks())->toBe([$first, $second])
        ->and($more->withoutLink($first)->getLinks())->toBe([$second])
        ->and($more->getLinks())->toBe([$first, $second])
        ->and(new Links()->getLinks())->toBe([]);
});

it('does not add the same link twice', function (): void {
    $link = new Link('/1', 'next');
    $links = new Links($link);

    expect($links->withLink($link))->toBe($links)
        ->and($links->withLink(new Link('/1', 'next'))->getLinks())->toHaveCount(2);
});

it('removes by identity and by equality', function (): void {
    $kept = new Link('/a', 'next', ['title' => 'different']);
    $links = new Links(new Link('/a', ['next', 'prev'], ['title' => 'A', 'type' => 'text/html', 'hreflang' => ['en']]), $kept);

    expect($links->withoutLink(new Link('/a', ['PREV', 'next'], ['hreflang' => 'en', 'type' => 'text/html', 'title' => 'A']))->getLinks())->toBe([$kept])
        ->and($links->withoutLink(new Link('/a', 'next', ['title' => 'other']))->getLinks())->toHaveCount(2)
        ->and($links->withoutLink(new Link('/b', 'next')))->toBe($links);
});

it('treats values as equal when they write the same header', function (): void {
    expect(Normal::of(new Link('/a b', 'next', ['crossorigin' => true, 'nopush' => false, 'n' => 5, 'list' => []])))
        ->toBe(Normal::of(new Link('/a%20b', 'NEXT', ['n' => '5', 'crossorigin' => true])))
        ->and(Normal::of(new Link('/', 'next', ['crossorigin' => true])))->not->toBe(Normal::of(new Link('/', 'next', ['crossorigin' => 'true'])))
        ->and(Normal::of(new Link('/', 'next', ['Title' => 'a'])))->toBe(Normal::of(new Link('/', 'next', ['title' => 'a'])))
        ->and(Normal::of(new ForeignLink('/', ['Next'], ['odd' => new stdClass()])))->toBeString();
});

it('finds links by relation regardless of case', function (): void {
    $ours = new Link('/1', ['next', 'https://example.com/Rel']);
    $theirs = new ForeignLink('/2', ['Next']);
    $links = new Links($ours, $theirs);

    expect($links->getLinksByRel('NEXT'))->toBe([$ours, $theirs])
        ->and($links->getLinksByRel('https://example.com/Rel'))->toBe([$ours])
        ->and($links->getLinksByRel('https://example.com/rel'))->toBe([])
        ->and($links->withoutLink(new Link('/2', 'next'))->getLinks())->toBe([$ours]);
});

it('returns the first link or href for a relation', function (): void {
    $links = new Links(new Link('/a', 'prev'), new Link('/b', 'next'), new Link('/c', 'next'));

    expect($links->first('next')?->getHref())->toBe('/b')
        ->and($links->href('Next'))->toBe('/b')
        ->and($links->first('last'))->toBeNull()
        ->and($links->href('last'))->toBeNull();
});

it('counts and iterates', function (): void {
    $a = new Link('/a', 'next');
    $b = new Link('/b', 'prev');
    $links = new Links($a, $b);

    expect(count($links))->toBe(2)
        ->and(iterator_to_array($links))->toBe([$a, $b]);
});

it('cannot be rebuilt in place', function (): void {
    $link = new Link('/a', 'next');
    $links = new Links($link);

    expect(static fn() => $links->__construct())->toThrow(Error::class, 'readonly')
        ->and($links->getLinks())->toBe([$link]);
});

it('survives serialization and checks what it unserializes', function (): void {
    $links = new Links(new Link('/a', 'next', ['title' => 'A']), new Link('/b', 'prev'));
    $copy = unserialize(serialize($links));

    expect($copy)->toEqual($links)
        ->and((string) $copy)->toBe((string) $links)
        ->and(static fn(): mixed => unserialize('O:24:"PsrComponents\\Link\\Links":1:{s:5:"links";a:1:{i:0;s:1:"x";}}'))->toThrow(Error::class, 'Invalid serialization data')
        ->and(static fn(): mixed => unserialize('O:24:"PsrComponents\\Link\\Links":0:{}'))->toThrow(Error::class, 'Invalid serialization data');
});

it('compares links with values that are not finite without warnings', function (): void {
    $links = new Links(new Link('/a', 'next', ['weight' => 1.5]));

    expect($links->withoutLink(new ForeignLink('/a', ['next'], ['weight' => NAN])))->toBe($links)
        ->and($links->withoutLink(new ForeignLink('/a', ['next'], ['weight' => INF])))->toBe($links)
        ->and(Normal::of(new ForeignLink('/a', ['next'], ['weight' => NAN])))->not->toBe(Normal::of(new ForeignLink('/a', ['next'], ['weight' => INF])));
});

it('warns when an evolved provider or message is discarded', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    $link = new Link('/1', 'next');
    $links = new Links($link);

    try {
        $links->withLink(new Link('/2', 'last'));
        $links->withoutLink($link);
        $links->addTo(new PsrComponents\Http\Message\Response());
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBe(array_map(
        static fn(string $method): string => "The return value of method PsrComponents\\Link\\Links::{$method}() should either be used or intentionally ignored by casting it as (void)",
        ['withLink', 'withoutLink', 'addTo'],
    ));
});

it('declares an Iterator, not the ArrayIterator behind it', function (): void {
    expect((string) new ReflectionMethod(Links::class, 'getIterator')->getReturnType())->toBe('Iterator');
});
