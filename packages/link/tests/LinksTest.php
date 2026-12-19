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
