<?php

declare(strict_types=1);

use PsrComponents\SimpleCache\Exceptions\InvalidKey;

it('advises a key the pool accepts when the pool rejected it', function (): void {
    $error = new InvalidKey('k', 'was rejected by the pool: too long', new RuntimeException('too long'));

    expect($error->getMessage())->toBe('Cache key "k" was rejected by the pool: too long. Use a key this pool accepts.')
        ->and($error->getPrevious())->toBeInstanceOf(RuntimeException::class);
});

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\SimpleCache\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
