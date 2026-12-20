<?php

declare(strict_types=1);

use PsrComponents\Log\Exceptions\StreamNotOpened;

it('carries the reason a stream was not opened', function (): void {
    $error = new StreamNotOpened('/var/log/app.log', reason: 'Permission denied');

    expect($error->reason)->toBe('Permission denied')
        ->and($error->getMessage())->toBe('Cannot open the log stream "/var/log/app.log": Permission denied.');
});

it('escapes control characters in the reason', function (): void {
    expect(new StreamNotOpened('/tmp/x', "fopen(\"a\nb\") failed")->getMessage())->toBe('Cannot open the log stream "/tmp/x": fopen("a\\nb") failed.');
});

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Log\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
