<?php

declare(strict_types=1);

use Psr\Link\EvolvableLinkInterface;
use Psr\Link\EvolvableLinkProviderInterface;
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;

it('never changes a link when evolving it', function (Closure $evolve): void {
    $link = new Link('/a', ['next'], ['title' => 'A']);
    $before = [$link->getHref(), $link->getRels(), $link->getAttributes(), $link->isTemplated()];
    $evolved = $evolve($link);

    expect($link)->toBeInstanceOf(EvolvableLinkInterface::class)
        ->and($evolved)->toBeInstanceOf(Link::class)
        ->and([$link->getHref(), $link->getRels(), $link->getAttributes(), $link->isTemplated()])->toBe($before);
})->with([
    'withHref' => [static fn(Link $link): Link => $link->withHref('/{b}')],
    'withRel' => [static fn(Link $link): Link => $link->withRel('prev')],
    'withoutRel' => [static fn(Link $link): Link => $link->withoutRel('next')],
    'withAttribute' => [static fn(Link $link): Link => $link->withAttribute('title', 'B')],
    'withoutAttribute' => [static fn(Link $link): Link => $link->withoutAttribute('title')],
]);

it('returns the getters PSR-13 describes', function (): void {
    $link = new Link('/a', ['next', 'prev'], ['title' => 'A', 'hreflang' => ['en', 'de']]);

    expect($link->getHref())->toBeString()
        ->and($link->getRels())->toBe(['next', 'prev'])
        ->and($link->getAttributes())->toBe(['title' => 'A', 'hreflang' => ['en', 'de']]);
});

it('never changes a provider when evolving it', function (): void {
    $link = new Link('/a', 'next');
    $links = new Links($link);
    (void) $links->withLink(new Link('/b', 'prev'));
    (void) $links->withoutLink($link);

    expect($links)->toBeInstanceOf(EvolvableLinkProviderInterface::class)
        ->and($links->getLinks())->toBe([$link])
        ->and($links->getLinksByRel('next'))->toBe([$link]);
});
