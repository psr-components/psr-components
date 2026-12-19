<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Uri;
use PsrComponents\Link\Exceptions\InvalidLink;
use PsrComponents\Link\Internal\Rules;
use PsrComponents\Link\Link;

function rejection(Closure $call): InvalidLink
{
    try {
        $call();
    } catch (InvalidLink $caught) {
        return $caught;
    }

    throw new LogicException('Expected InvalidLink.');
}

it('builds a link and evolves it immutably', function (): void {
    $link = new Link('/a', 'next', ['title' => 'A']);
    $changed = $link->withHref('/b')->withRel('last')->withoutRel('next')->withAttribute('type', 'text/html')->withoutAttribute('title');

    expect([$link->getHref(), $link->getRels(), $link->getAttributes()])->toBe(['/a', ['next'], ['title' => 'A']])
        ->and([$changed->getHref(), $changed->getRels(), $changed->getAttributes()])->toBe(['/b', ['last'], ['type' => 'text/html']])
        ->and($link->withRel('prev'))->not->toBe($link)
        ->and($link->withRel('next'))->toBe($link)
        ->and(new Link()->getHref())->toBe('');
});

it('accepts one relation or a list and drops duplicates', function (): void {
    expect(new Link('/', ['next', 'last', 'next'])->getRels())->toBe(['next', 'last'])
        ->and(new Link('/', 'next')->withRel('next')->getRels())->toBe(['next'])
        ->and(new Link('/')->getRels())->toBe([]);
});

it('keeps numeric relations as strings', function (): void {
    expect(new Link('/', ['1', '2', '1'])->getRels())->toBe(['1', '2'])
        ->and(new Link('/', '0')->withRel('7')->getRels())->toBe(['0', '7']);
});

it('lower-cases registered relations and keeps extension relations', function (): void {
    $link = new Link('/', ['Next', 'https://example.com/Rel']);

    expect($link->getRels())->toBe(['next', 'https://example.com/Rel'])
        ->and($link->withoutRel('NEXT')->getRels())->toBe(['https://example.com/Rel'])
        ->and($link->withoutRel('https://example.com/rel')->getRels())->toBe(['next', 'https://example.com/Rel'])
        ->and($link->withRel('LAST')->getRels())->toBe(['next', 'https://example.com/Rel', 'last']);
});

it('detects templated hrefs', function (): void {
    expect(new Link('/users/{id}')->isTemplated())->toBeTrue()
        ->and(new Link('/users/7')->isTemplated())->toBeFalse()
        ->and(new Link('/users/{')->isTemplated())->toBeFalse();
});

it('casts Stringable hrefs and attribute values', function (): void {
    $link = new Link(new Uri('https://example.com/a'))->withAttribute('anchor', new Uri('#top'))->withAttribute('hreflang', [new Uri('en'), 'de']);

    expect($link->getHref())->toBe('https://example.com/a')
        ->and($link->getAttributes())->toBe(['anchor' => '#top', 'hreflang' => ['en', 'de']])
        ->and(new Link('/')->withHref(new Uri('/b'))->getHref())->toBe('/b');
});

it('keeps scalar attribute types', function (): void {
    expect(new Link('/', 'next', ['crossorigin' => true, 'nopush' => false, 'priority' => 3, 'weight' => 0.5])->getAttributes())
        ->toBe(['crossorigin' => true, 'nopush' => false, 'priority' => 3, 'weight' => 0.5]);
});

it('rejects what a header cannot carry', function (Closure $build, string $reason, ?string $attribute): void {
    $exception = rejection($build);

    expect($exception->getMessage())->toContain($reason)
        ->and($exception->attribute)->toBe($attribute);
})->with([
    'an empty relation' => [fn() => new Link('/', ''), 'relation', null],
    'a relation with a space' => [fn() => new Link('/', 'a b'), 'relation', null],
    'a relation with a quote' => [fn() => new Link('/')->withRel('a"b'), 'relation', null],
    'a relation with a comma' => [fn() => new Link('/', ['next', 'a,b']), 'relation', null],
    'a relation with a semicolon' => [fn() => new Link('/', 'a;b'), 'relation', null],
    'an empty attribute name' => [fn() => new Link('/', 'next', ['' => 'x']), 'token', ''],
    'an attribute name with a space' => [fn() => new Link('/')->withAttribute('foo bar', 'x'), 'token', 'foo bar'],
    'an attribute name with a semicolon' => [fn() => new Link('/')->withAttribute('a;b', 'x'), 'token', 'a;b'],
    'rel as an attribute' => [fn() => new Link('/')->withAttribute('REL', 'x'), 'withRel', 'REL'],
    'an extended attribute name' => [fn() => new Link('/')->withAttribute('title*', 'x'), 'title', 'title*'],
    'an object value' => [fn() => new Link('/', 'next', ['type' => new stdClass()]), 'stdClass', 'type'],
    'a nested array value' => [fn() => new Link('/', 'next', ['type' => [['a']]]), 'array', 'type'],
    'a line feed in the href' => [fn() => new Link("/a\nb"), 'line break', null],
    'a carriage return in a value' => [fn() => new Link('/')->withAttribute('title', "a\rb"), 'line break', 'title'],
    'a NUL byte in a list value' => [fn() => new Link('/')->withAttribute('title', ['ok', "a\0b"]), 'line break', 'title'],
    'invalid UTF-8 in the href' => [fn() => new Link("/\xff"), 'UTF-8', null],
    'invalid UTF-8 in a value' => [fn() => new Link('/')->withAttribute('title', "\xff"), 'UTF-8', 'title'],
    'a line feed in a relation' => [fn() => new Link('/', "a\nb"), 'relation', null],
]);

it('keeps attribute order and replaces on withAttribute', function (): void {
    $link = new Link('/', 'next', ['a' => '1', 'b' => '2'])->withAttribute('a', '3')->withAttribute('c', '4');

    expect($link->getAttributes())->toBe(['a' => '3', 'b' => '2', 'c' => '4']);
});

it('keeps its memory of checked relations and names bounded', function (): void {
    for ($index = 0; $index < 600; $index++) {
        new Link('/', "rel-{$index}", ["name-{$index}" => 'value']);
    }

    expect(count(Rules::$rels))->toBeLessThanOrEqual(256)
        ->and(count(Rules::$names))->toBeLessThanOrEqual(256)
        ->and(new Link('/', 'REL-1', ['name-1' => 'v'])->getRels())->toBe(['rel-1']);
});

it('names the relation it rejects', function (): void {
    expect(rejection(fn() => new Link('/', 'bad rel'))->getMessage())->toContain('"bad rel"');
});
