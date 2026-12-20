<?php

declare(strict_types=1);

use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Exceptions\InvalidTime;
use PsrComponents\Clock\Exceptions\InvalidTimezone;
use PsrComponents\Clock\Operation;

it('says which call it rejected and what a duration must be', function (Operation $operation, string $message): void {
    $exception = new InvalidDuration(-1.0, $operation);

    expect($exception->getMessage())->toBe($message . ' Pass a finite number of seconds from 0 to 9223372036854.')
        ->and($exception->operation)->toBe($operation);
})->with([
    'sleep' => [Operation::Sleep, 'Cannot sleep for -1 seconds.'],
    'wait' => [Operation::Wait, 'Cannot wait for -1 seconds.'],
    'advance' => [Operation::Advance, 'Cannot advance the clock by -1 seconds.'],
    'expect' => [Operation::Expect, 'Cannot expect a sleep of -1 seconds.'],
]);

it('rejects a sleep unless told otherwise', function (): void {
    expect(new InvalidDuration(NAN))
        ->operation->toBe(Operation::Sleep)
        ->getMessage()->toStartWith('Cannot sleep for NAN seconds.');
});

it('names each operation with a string', function (): void {
    expect(array_map(static fn(Operation $operation): string => $operation->value, Operation::cases()))
        ->toBe(['sleep', 'wait', 'advance', 'expect'])
        ->and(json_encode(new InvalidDuration(-1.0, Operation::Advance)->operation))->toBe('"advance"');
});

it('escapes control characters in what it was given', function (Closure $make, string $shown): void {
    expect($make()->getMessage())->toContain($shown)->not->toMatch('/[\x00-\x1f\x7f]/');
})->with([
    'time' => [static fn(): Throwable => new InvalidTime("noon\nInjected: yes"), '"noon\\nInjected: yes"'],
    'timezone' => [static fn(): Throwable => new InvalidTimezone("Mars\r\nInjected"), '"Mars\\r\\nInjected"'],
]);

it('marks every exception constructor internal except InvalidDuration, which custom clocks throw', function (string $class): void {
    $internal = str_contains((string) new ReflectionMethod($class, '__construct')->getDocComment(), '@internal');

    expect($internal)->toBe($class !== InvalidDuration::class);
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Clock\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
