<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Uri;
use PsrComponents\Link\Exceptions\InvalidLink;
use PsrComponents\Link\Internal\Rules;
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;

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

it('rejects a float that is not finite', function (float $value): void {
    $built = rejection(static fn(): Link => new Link('/', 'next', ['weight' => $value]));
    $added = rejection(static fn(): Link => new Link('/', 'next')->withAttribute('weight', [1.5, $value]));

    expect($built->attribute)->toBe('weight')
        ->and($built->getMessage())->toContain('finite')
        ->and($added->attribute)->toBe('weight');
})->with(['NAN' => [NAN], 'INF' => [INF], '-INF' => [-INF]]);

it('refuses relations that are not strings whatever it has checked before', function (mixed $rel): void {
    new Link('/', '1');

    expect(static fn(): Link => new Link('/', [$rel]))->toThrow(TypeError::class);
})->with(['int' => [1], 'bool' => [true]]);

it('cannot be rebuilt in place', function (): void {
    $link = new Link('/a', 'next', ['title' => 'A']);

    expect(static fn() => $link->__construct('/evil', 'prev'))->toThrow(Error::class, 'readonly')
        ->and([$link->getHref(), $link->getRels(), $link->getAttributes()])->toBe(['/a', ['next'], ['title' => 'A']]);
});

it('survives serialization and checks what it unserializes', function (): void {
    $link = new Link('/a', ['next', 'last'], ['title' => 'A', 'hreflang' => ['en', 'de'], 'crossorigin' => true, 7 => 'seven']);
    $copy = unserialize(serialize($link));
    $tampered = static fn(string $from, string $to): string => str_replace(\sprintf('s:%d:"%s"', \strlen($from), $from), \sprintf('s:%d:"%s"', \strlen($to), $to), serialize($link));

    expect($copy)->toEqual($link)
        ->and($copy)->not->toBe($link)
        ->and(rejection(static fn(): mixed => unserialize($tampered('next', "next\r\nX-Injected: 1"))))->toBeInstanceOf(InvalidLink::class)
        ->and(rejection(static fn(): mixed => unserialize($tampered('/a', "/a\r\nX-Injected: 1"))))->toBeInstanceOf(InvalidLink::class)
        ->and(rejection(static fn(): mixed => unserialize($tampered('title', 'rel'))))->toBeInstanceOf(InvalidLink::class)
        ->and(static fn(): mixed => unserialize('O:23:"PsrComponents\\Link\\Link":1:{s:4:"href";i:1;}'))->toThrow(Error::class, 'Invalid serialization data')
        ->and(static fn(): mixed => unserialize('O:23:"PsrComponents\\Link\\Link":3:{s:4:"href";s:1:"/";s:4:"rels";a:1:{i:0;i:1;}s:10:"attributes";a:0:{}}'))->toThrow(Error::class, 'Invalid serialization data');
});

it('warns when an evolved link is discarded', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    $link = new Link('/1', 'next', ['title' => 'One']);

    try {
        $link->withHref('/2');
        $link->withRel('last');
        $link->withoutRel('next');
        $link->withAttribute('type', 'text/html');
        $link->withoutAttribute('title');
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBe(array_map(
        static fn(string $method): string => "The return value of method PsrComponents\\Link\\Link::{$method}() should either be used or intentionally ignored by casting it as (void)",
        ['withHref', 'withRel', 'withoutRel', 'withAttribute', 'withoutAttribute'],
    ));
});

it('keeps relations canonical, ordered and unique however the list arrives', function (): void {
    new Link('/', ['next', 'preload']);

    expect(new Link('/', ['next', 'preload'])->getRels())->toBe(['next', 'preload'])
        ->and(new Link('/', ['next', 'preload', 'next'])->getRels())->toBe(['next', 'preload'])
        ->and(new Link('/', ['preload', 'Next', 'next'])->getRels())->toBe(['preload', 'next'])
        ->and(new Link('/', [1 => 'preload', 0 => 'next'])->getRels())->toBe(['preload', 'next'])
        ->and(new Link('/', ['a' => 'next', 'b' => 'last'])->getRels())->toBe(['next', 'last'])
        ->and(new Link('/', ['cold-rel-' . bin2hex(random_bytes(4))])->getRels())->toHaveCount(1)
        ->and(new Link('/', [])->getRels())->toBe([]);
});

it('accepts non-ASCII UTF-8 in the href and in attribute values', function (): void {
    new Link('/', 'next', ['title' => 'warm']);

    expect(new Link('/a', 'next', ['title' => 'Übersicht'])->getAttributes())->toBe(['title' => 'Übersicht'])
        ->and(new Link('/é', 'next', ['title' => 'plain'])->getHref())->toBe('/é')
        ->and(new Link('/é', 'next', ['title' => 'ü', 'type' => 'text/html'])->getAttributes())->toBe(['title' => 'ü', 'type' => 'text/html'])
        ->and(new Link('/a', 'next', ['crossorigin' => true, 'title' => 'ü', 'hreflang' => ['en', 'dé']])->getAttributes())->toBe(['crossorigin' => true, 'title' => 'ü', 'hreflang' => ['en', 'dé']])
        ->and(new Link('/a', 'next', [])->getAttributes())->toBe([]);
});

it('rejects header injection in any value whatever the others hold', function (Closure $build, string $reason, ?string $attribute): void {
    new Link('/', 'next', ['title' => 'warm', 'type' => 'warm']);
    $exception = rejection($build);

    expect($exception->getMessage())->toContain($reason)
        ->and($exception->attribute)->toBe($attribute);
})->with([
    'a CR LF in the href beside a non-ASCII value' => [fn() => new Link("/a\r\nSet-Cookie: x", 'next', ['title' => 'é']), 'line break', null],
    'a CR LF in the href beside a plain value' => [fn() => new Link("/a\r\nSet-Cookie: x", 'next', ['title' => 'plain']), 'line break', null],
    'a CR LF in the href before a bad relation' => [fn() => new Link("/a\r\nSet-Cookie: x", 'a b', ['title' => "a\r\nb"]), 'line break', null],
    'a CR LF in a value beside a clean href' => [fn() => new Link('/a', 'next', ['title' => "a\r\nSet-Cookie: x"]), 'line break', 'title'],
    'a CR LF in a value after a plain one' => [fn() => new Link('/a', 'next', ['type' => 'text/html', 'title' => "a\r\nb"]), 'line break', 'title'],
    'a CR LF in a value after a non-ASCII one' => [fn() => new Link('/a', 'next', ['type' => 'é', 'title' => "a\r\nb"]), 'line break', 'title'],
    'a CR LF in a value after a bool' => [fn() => new Link('/a', 'next', ['crossorigin' => true, 'title' => "a\r\nb"]), 'line break', 'title'],
    'a CR LF in a value before an int' => [fn() => new Link('/a', 'next', ['title' => "a\r\nb", 'priority' => 1]), 'line break', 'title'],
    'a CR LF in a value under a new name' => [fn() => new Link('/a', 'next', ['x-fresh-name' => "a\nb"]), 'line break', 'x-fresh-name'],
    'a NUL byte in a list value' => [fn() => new Link('/a', 'next', ['title' => ['ok', "a\0b"]]), 'line break', 'title'],
    'a CR in a Stringable value' => [fn() => new Link('/a', 'next', ['title' => new Uri('/x'), 'type' => "a\rb"]), 'line break', 'type'],
    'invalid UTF-8 in a value beside a clean href' => [fn() => new Link('/a', 'next', ['title' => "\xff"]), 'UTF-8', 'title'],
    'invalid UTF-8 in the href beside a clean value' => [fn() => new Link("/\xff", 'next', ['title' => 'plain']), 'UTF-8', null],
    'a relation error before a bad value' => [fn() => new Link('/a', ['next', 'a b'], ['title' => "a\r\nb"]), 'relation', null],
]);

it('stays unchanged when the arrays it was built from change through references', function (): void {
    new Link('/', ['next'], ['title' => 'warm']);
    $rel = 'next';
    $title = 'ok';
    $rels = [&$rel];
    $attributes = ['title' => &$title];
    $link = new Link('/a', $rels, $attributes);
    $rel = "evil\r\nSet-Cookie: x";
    $title = "evil\r\nSet-Cookie: x";

    expect($link->getRels())->toBe(['next'])
        ->and($link->getAttributes())->toBe(['title' => 'ok'])
        ->and((string) new Links($link))->toBe('</a>; rel="next"; title="ok"');
});
