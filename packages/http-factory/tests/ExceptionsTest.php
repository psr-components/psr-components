<?php

declare(strict_types=1);

use PsrComponents\Http\Factory\Exceptions\FileNotOpened;
use PsrComponents\Http\Factory\Exceptions\InvalidUriType;

it('carries the reason a file was not opened', function (): void {
    $error = new FileNotOpened('/tmp/x', 'r', reason: 'it is a directory');

    expect($error->reason)->toBe('it is a directory')
        ->and($error->getMessage())->toBe('Cannot open "/tmp/x" with mode "r": it is a directory.');
});

it('escapes control characters in the mode and the reason', function (): void {
    expect(new FileNotOpened('/tmp/x', "r\n", "No such file \"a\nb\"")->getMessage())
        ->toBe('Cannot open "/tmp/x" with mode "r\\n": No such file "a\\nb".');
});

it('says what to pass instead of a URI of the wrong type', function (): void {
    expect(new InvalidUriType('int')->getMessage())->toBe('A URI must be a string or a UriInterface; got int. Pass a string such as "https://example.com/", or a UriInterface.');
});

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Http\\Factory\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
