<?php

declare(strict_types=1);

use PsrComponents\EventDispatcher\Exceptions\InvalidListener;

it('carries the listener and the reason', function (): void {
    $error = new InvalidListener('App\\Audit::record', reason: 'takes no parameter');

    expect($error->listener)->toBe('App\\Audit::record')
        ->and($error->reason)->toBe('takes no parameter')
        ->and($error->getMessage())->toBe('The listener App\\Audit::record takes no parameter.');
});

it('escapes control characters in the reason', function (): void {
    expect(new InvalidListener('a', "listens to \"A\nB\"")->getMessage())->toBe('The listener a listens to "A\\nB".');
});

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\EventDispatcher\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
