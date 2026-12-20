<?php

declare(strict_types=1);

use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Exceptions\InvalidTime;
use PsrComponents\Clock\Exceptions\InvalidTimezone;

it('says what a duration must be', function (): void {
    expect(new InvalidDuration(-1.0)->getMessage())->toBe('-1 seconds is not a valid duration. Pass a finite number of seconds from 0 to 9223372036854.')
        ->and(new InvalidDuration(NAN)->getMessage())->toStartWith('NAN seconds is not a valid duration.');
});

it('escapes control characters in what it was given', function (Closure $make, string $shown): void {
    expect($make()->getMessage())->toContain($shown)->not->toMatch('/[\x00-\x1f\x7f]/');
})->with([
    'time' => [static fn(): Throwable => new InvalidTime("noon\nInjected: yes"), '"noon\\nInjected: yes"'],
    'timezone' => [static fn(): Throwable => new InvalidTimezone("Mars\r\nInjected"), '"Mars\\r\\nInjected"'],
]);

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Clock\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
