<?php

declare(strict_types=1);

use PsrComponents\Link\Internal\Resolver;

it('resolves the RFC 3986 normal examples', function (string $reference, string $expected): void {
    expect(Resolver::resolve($reference, 'http://a/b/c/d;p?q'))->toBe($expected);
})->with([
    ['g:h', 'g:h'], ['g', 'http://a/b/c/g'], ['./g', 'http://a/b/c/g'], ['g/', 'http://a/b/c/g/'], ['/g', 'http://a/g'],
    ['//g', 'http://g'], ['?y', 'http://a/b/c/d;p?y'], ['g?y', 'http://a/b/c/g?y'], ['#s', 'http://a/b/c/d;p?q#s'],
    ['g#s', 'http://a/b/c/g#s'], ['g?y#s', 'http://a/b/c/g?y#s'], [';x', 'http://a/b/c/;x'], ['g;x', 'http://a/b/c/g;x'],
    ['g;x?y#s', 'http://a/b/c/g;x?y#s'], ['', 'http://a/b/c/d;p?q'], ['.', 'http://a/b/c/'], ['./', 'http://a/b/c/'],
    ['..', 'http://a/b/'], ['../', 'http://a/b/'], ['../g', 'http://a/b/g'], ['../..', 'http://a/'], ['../../', 'http://a/'],
    ['../../g', 'http://a/g'],
]);

it('resolves the RFC 3986 abnormal examples', function (string $reference, string $expected): void {
    expect(Resolver::resolve($reference, 'http://a/b/c/d;p?q'))->toBe($expected);
})->with([
    ['../../../g', 'http://a/g'], ['../../../../g', 'http://a/g'], ['/./g', 'http://a/g'], ['/../g', 'http://a/g'],
    ['g.', 'http://a/b/c/g.'], ['.g', 'http://a/b/c/.g'], ['g..', 'http://a/b/c/g..'], ['..g', 'http://a/b/c/..g'],
    ['./../g', 'http://a/b/g'], ['./g/.', 'http://a/b/c/g/'], ['g/./h', 'http://a/b/c/g/h'], ['g/../h', 'http://a/b/c/h'],
    ['g;x=1/./y', 'http://a/b/c/g;x=1/y'], ['g;x=1/../y', 'http://a/b/c/y'], ['g?y/./x', 'http://a/b/c/g?y/./x'],
    ['g?y/../x', 'http://a/b/c/g?y/../x'], ['g#s/./x', 'http://a/b/c/g#s/./x'], ['g#s/../x', 'http://a/b/c/g#s/../x'],
    ['http:g', 'http:g'],
]);

it('removes dot segments from a rootless path as RFC 3986 does', function (string $reference, string $base, string $expected): void {
    expect(Resolver::resolve($reference, $base))->toBe($expected);
})->with([
    ['../c', 'urn:a/b', 'urn:/c'],
    ['..', 'foo:a/b', 'foo:/'],
    ['../../c', 'foo:a/b', 'foo:/c'],
    ['.', 'foo:a/b', 'foo:a/'],
    ['./c/../d', 'foo:a/b', 'foo:a/d'],
    ['c/./d/..', 'foo:a/b', 'foo:a/c/'],
    ['foo:../c', 'http://x/', 'foo:c'],
    ['foo:a/./../c', 'http://x/', 'foo:/c'],
    ['foo:.', 'http://x/', 'foo:'],
    ['foo:..', 'http://x/', 'foo:'],
]);

it('merges into a base with an authority and no path', function (): void {
    expect(Resolver::resolve('g', 'http://a'))->toBe('http://a/g')
        ->and(Resolver::resolve('g', 'urn:example:a'))->toBe('urn:g');
});
