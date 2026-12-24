<?php

declare(strict_types=1);

use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Http\Client\Internal\RetryAfter;
use PsrComponents\Http\Client\Internal\Wait;
use PsrComponents\Http\Message\Response;

it('reads Retry-After as seconds or an HTTP date', function (?string $value, ?float $seconds): void {
    $response = $value === null ? new Response(503) : new Response(503, ['Retry-After' => $value]);

    expect(RetryAfter::seconds($response, new FakeClock('2026-12-17T12:00:00+00:00')))->toBe($seconds);
})->with([
    'absent' => [null, null],
    'delta seconds' => ['120', 120.0],
    'zero' => ['0', 0.0],
    'a decimal' => ['1.5', 1.5],
    'spaces' => [' 3 ', 3.0],
    'IMF-fixdate' => ['Thu, 17 Dec 2026 12:00:10 GMT', 10.0],
    'a past date' => ['Thu, 17 Dec 2026 11:59:00 GMT', 0.0],
    'negative' => ['-5', null],
    'empty' => ['', null],
    'garbage' => ['soon', null],
    'an impossible date' => ['Thu, 32 Dec 2026 12:00:10 GMT', null],
]);

it('ignores a Retry-After that a foreign response ends in a line feed or a vertical tab', function (string $value): void {
    $response = $this->createStub(Psr\Http\Message\ResponseInterface::class);
    $response->method('getHeaderLine')->willReturn($value);

    expect(RetryAfter::seconds($response, new FakeClock('2026-12-17T12:00:00+00:00')))->toBeNull();
})->with(["5\n", "5\r\n", "\n5", "5\v"]);

it('sleeps on a SleepingClock', function (): void {
    $clock = new FakeClock();
    Wait::for($clock, 1.25);

    $clock->assertSlept(1.25, 1);
});

it('blocks for real on any other clock', function (): void {
    $clock = new readonly class implements Psr\Clock\ClockInterface {
        public function now(): DateTimeImmutable
        {
            return new SystemClock()->now();
        }
    };
    $started = hrtime(true);
    Wait::for($clock, 0.05);

    expect((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(0.05);
});
