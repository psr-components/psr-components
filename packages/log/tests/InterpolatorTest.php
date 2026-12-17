<?php

declare(strict_types=1);

use PsrComponents\Log\Internal\Interpolator;
use PsrComponents\Log\Tests\Fixtures\Colour;
use PsrComponents\Log\Tests\Fixtures\Direction;

it('interpolates PSR-3 placeholders', function (): void {
    expect(Interpolator::interpolate('{Message {nothing} {user} {foo.bar} a}', ['user' => 'Bob', 'foo.bar' => 'Bar']))
        ->toBe('{Message {nothing} Bob Bar a}');
});

it('turns context values into text', function (mixed $value, string $text): void {
    expect(Interpolator::interpolate('[{v}]', ['v' => $value]))->toBe("[{$text}]");
})->with([
    'string' => ['s', 's'],
    'zero' => [0, '0'],
    'float' => [0.5, '0.5'],
    'true' => [true, 'true'],
    'false' => [false, 'false'],
    'null' => [null, ''],
    'stringable' => [new class implements Stringable {
        public function __toString(): string
        {
            return 'DUMMY';
        }
    }, 'DUMMY'],
    'date' => [new DateTimeImmutable('2026-12-17T07:14:02.5+00:00'), '2026-12-17T07:14:02.500000+00:00'],
    'backed enum' => [Colour::Red, 'red'],
    'pure enum' => [Direction::North, 'North'],
    'exception' => [new RuntimeException('boom'), 'RuntimeException: boom'],
]);

it('leaves placeholders for values it cannot show', function (mixed $value): void {
    expect(Interpolator::interpolate('[{v}]', ['v' => $value]))->toBe('[{v}]');
})->with([
    'array' => [['a']],
    'object' => [new stdClass()],
    'closure' => [fn(): Closure => fn(): null => null],
    'resource' => [fopen('php://memory', 'r')],
]);

it('returns a template unchanged when there is nothing to replace', function (): void {
    expect(Interpolator::interpolate('{user} logged in', []))->toBe('{user} logged in')
        ->and(Interpolator::interpolate('logged in', ['user' => 'Bob']))->toBe('logged in');
});

it('keeps the placeholder when a value throws while being converted', function (): void {
    expect(Interpolator::interpolate('[{v}]', ['v' => new PsrComponents\Log\Tests\Fixtures\Boom()]))->toBe('[{v}]');
});
