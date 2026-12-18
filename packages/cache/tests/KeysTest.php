<?php

declare(strict_types=1);

use PsrComponents\Cache\Exceptions\InvalidKey;
use PsrComponents\Cache\Exceptions\InvalidTag;
use PsrComponents\Cache\Internal\Keys;

dataset('valid keys', [
    'one character' => ['a'],
    'PSR-6 characters' => ['A_z.09'],
    '64 bytes' => [str_repeat('k', 64)],
    '300 bytes' => [str_repeat('k', 300)],
    'UTF-8' => ['ключ'],
    'dashes and spaces' => ['user-42 profile'],
]);

dataset('reserved characters', [['{'], ['}'], ['('], [')'], ['/'], ['\\'], ['@'], [':']]);

it('accepts keys, tags and namespaces', function (string $key): void {
    expect(Keys::key($key))->toBe($key)
        ->and(Keys::tag($key))->toBe($key)
        ->and(Keys::namespace($key))->toBe($key);
})->with('valid keys');

it('rejects an empty key or tag', function (): void {
    expect(static fn() => Keys::key(''))->toThrow(InvalidKey::class, 'Cache key "" is empty.')
        ->and(static fn() => Keys::tag(''))->toThrow(InvalidTag::class, 'Cache tag "" is empty.');
});

it('allows an empty namespace', function (): void {
    expect(Keys::namespace(''))->toBe('');
});

it('rejects reserved characters', function (string $character): void {
    try {
        Keys::key('a' . $character . 'b');
        $this->fail('No exception');
    } catch (InvalidKey $error) {
        expect($error)->toBeInstanceOf(Psr\Cache\InvalidArgumentException::class)
            ->and($error->key)->toBe('a' . $character . 'b')
            ->and($error->getMessage())->toContain('reserved character "' . $character . '"')
            ->and($error->getMessage())->toContain('such as "user.42"');
    }

    expect(static fn() => Keys::tag($character))->toThrow(InvalidTag::class)
        ->and(static fn() => Keys::namespace($character))->toThrow(InvalidKey::class);
})->with('reserved characters');

it('escapes control characters in messages', function (): void {
    expect(static fn() => Keys::key("a\n:"))->toThrow(InvalidKey::class, 'Cache key "a\\n:"');
});
