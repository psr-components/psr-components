<?php

declare(strict_types=1);

use PsrComponents\Link\Exceptions\InvalidLink;
use PsrComponents\Link\Exceptions\LinkNotWritable;
use PsrComponents\Link\Link;

it('takes the attribute at fault before the reason', function (): void {
    $error = new InvalidLink('title', reason: 'The value of "title" is NAN.');

    expect($error->attribute)->toBe('title')
        ->and($error->reason)->toBe('The value of "title" is NAN.')
        ->and($error->getMessage())->toBe('The value of "title" is NAN.')
        ->and(new InvalidLink(null, 'x')->attribute)->toBeNull();
});

it('escapes control characters in the reason', function (): void {
    expect(new InvalidLink(null, "a\nb")->getMessage())->toBe('a\\nb')
        ->and(new LinkNotWritable(new Link('/a'), "It holds \"a\nb\".")->getMessage())->toBe('The link to "/a" can\'t be written as a Link header. It holds "a\\nb".');
});

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Link\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
