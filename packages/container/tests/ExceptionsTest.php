<?php

declare(strict_types=1);

use Psr\Container\ContainerExceptionInterface;
use PsrComponents\Container\Exceptions\InvalidDefinition;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Exceptions\PlanFileNotReadable;
use PsrComponents\Container\Exceptions\PlanFileNotWritable;

it('reports a bad definition as an invalid argument', function (): void {
    $error = new InvalidDefinition('logger', 'is 42. Use a class name.');

    expect($error)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($error)->toBeInstanceOf(ContainerExceptionInterface::class)
        ->and($error->reason)->toBe('is 42. Use a class name.');
});

it('explains a missing service with the reason it was given', function (): void {
    $error = new NotFound('cache', 'is not one of the entries. Add it');

    expect($error->reason)->toBe('is not one of the entries. Add it')
        ->and($error->getMessage())->toBe('No service "cache": it is not one of the entries. Add it.');
});

it('escapes control characters in what it was given', function (Closure $make, string $shown): void {
    expect($make()->getMessage())->toContain($shown)->not->toMatch('/[\x00-\x1f\x7f]/');
})->with([
    'not found' => [static fn(): Throwable => new NotFound("a\nb", "is not \"a\nb\""), 'No service "a\\nb": it is not "a\\nb"'],
    'plan not readable' => [static fn(): Throwable => new PlanFileNotReadable('/tmp/plans.php', "it is not valid PHP: \"a\nb\""), '"a\\nb"'],
    'plan not writable' => [static fn(): Throwable => new PlanFileNotWritable('/tmp/plans.php', "its directory \"a\nb\" is missing"), '"a\\nb"'],
]);

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Container\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
