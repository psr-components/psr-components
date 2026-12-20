<?php

declare(strict_types=1);

use Psr\Cache\InvalidArgumentException;
use PsrComponents\Cache\Exceptions\InvalidBeta;
use PsrComponents\Cache\Exceptions\InvalidOption;
use PsrComponents\Cache\Exceptions\ValueNotSerializable;

it('explains a bad beta', function (): void {
    expect(new InvalidBeta(-1.0))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(new InvalidBeta(-1.0)->getMessage())->toBe('The beta of -1 is not allowed: pass 0 to turn early recomputation off, 1.0 for the default, or a larger number to recompute earlier.')
        ->and(new InvalidBeta(NAN)->getMessage())->toStartWith('The beta of NAN is not allowed');
});

it('explains a bad option', function (): void {
    $error = new InvalidOption('lockTimeout', 'must be greater than 0; got -1. Pass a number of seconds, such as 10');

    expect($error)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($error->option)->toBe('lockTimeout')
        ->and($error->getMessage())->toBe('The lockTimeout option must be greater than 0; got -1. Pass a number of seconds, such as 10.');
});

it('explains a value that cannot be cached', function (): void {
    $error = new ValueNotSerializable("user\n42", 'a Closure');

    expect($error)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($error->type)->toBe('a Closure')
        ->and($error->getMessage())->toBe('Cannot cache "user\\n42": it holds a Closure, which cannot be serialized. Cache plain data instead, such as an array or a value object without closures or resources.');
});

it('says how to enable APCu', function (bool $loaded, string $hint): void {
    $error = new PsrComponents\Cache\Exceptions\ApcuUnavailable($loaded);

    expect($error)->toBeInstanceOf(Psr\Cache\CacheException::class)
        ->and($error->extensionLoaded)->toBe($loaded)
        ->and($error->getMessage())->toContain($hint)->toContain('apc.enable_cli=1');
})->with([
    'loaded' => [true, 'disabled'],
    'missing' => [false, 'pecl install apcu'],
]);

it('explains directory and platform errors', function (Closure $make, string $hint): void {
    $error = $make();

    expect($error)->toBeInstanceOf(Psr\Cache\CacheException::class)
        ->and($error->getMessage())->toContain($hint);
})->with([
    'unsafe' => [static fn(): Throwable => new PsrComponents\Cache\Exceptions\UnsafeDirectory("/tmp/x\n", 'is a symbolic link'), 'directory:'],
    'not writable' => [static fn(): Throwable => new PsrComponents\Cache\Exceptions\DirectoryNotWritable('/tmp/x'), 'directory:'],
    'platform' => [static fn(): Throwable => new PsrComponents\Cache\Exceptions\UnsupportedPlatform('Windows'), 'ApcuPool'],
    'posix' => [static fn(): Throwable => new PsrComponents\Cache\Exceptions\PosixUnavailable(), 'ext-posix'],
]);

it('escapes control characters in what it was given', function (Closure $make, string $shown): void {
    expect($make()->getMessage())->toContain($shown)->not->toMatch('/[\x00-\x1f\x7f]/');
})->with([
    'option' => [static fn(): Throwable => new InvalidOption('namespace', "is \"a\nb\""), '"a\\nb"'],
    'key' => [static fn(): Throwable => new PsrComponents\Cache\Exceptions\InvalidKey("a\nb", "contains \"\n\""), '"a\\nb" contains "\\n"'],
    'tag' => [static fn(): Throwable => new PsrComponents\Cache\Exceptions\InvalidTag("a\nb", "contains \"\n\""), '"a\\nb" contains "\\n"'],
    'unsafe directory' => [static fn(): Throwable => new PsrComponents\Cache\Exceptions\UnsafeDirectory('/tmp/x', "is\na link"), 'it is\\na link'],
]);

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Cache\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));

it('carries the directory and the reason', function (): void {
    $error = new PsrComponents\Cache\Exceptions\UnsafeDirectory('/tmp/x', 'is a symbolic link');

    expect($error->directory)->toBe('/tmp/x')
        ->and($error->reason)->toBe('is a symbolic link')
        ->and(new PsrComponents\Cache\Exceptions\DirectoryNotWritable('/tmp/y')->directory)->toBe('/tmp/y')
        ->and(new PsrComponents\Cache\Exceptions\UnsupportedPlatform('Windows')->os)->toBe('Windows');
});
