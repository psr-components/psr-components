<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Testing\Loopback;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

it('makes a deadline on the monotonic clock', function (): void {
    $before = hrtime(true);
    $until = Socket::deadline(5_000_000);
    $after = hrtime(true);

    expect(Socket::deadline(null))->toBeNull()
        ->and(Socket::deadline(0))->toBe(0)
        ->and($until)->toBeGreaterThanOrEqual($before + 5_000_000)->toBeLessThanOrEqual($after + 5_000_000)
        ->and(Socket::deadline(PHP_INT_MAX))->toBe(9_223_372_036_854_775_000);
});

it('makes a deadline on a loop\'s clock when it is given one', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $loop = new Loop($clock, null, 100_000_000);
    $clock->advance(2);

    expect(Socket::deadline(5_000, $loop))->toBe(2_000_005_000)
        ->and(Socket::deadline(null, $loop))->toBeNull()
        ->and(Socket::deadline(0, $loop))->toBe(0);
});

it('throws SocketClosed from a wait for a turn whose timeout passes in the pass that closes the socket', function (): void {
    [$seen] = Virtual::run(static function (): array {
        [$a, $b] = Loopback::pair();
        $seen = [];
        Scope::open(static function (Scope $scope) use ($a, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->read();
                } catch (SocketClosed) {
                    $seen[] = 'holder';
                }
            });
            $scope->spawn(static function () use ($a): void {
                Task::sleep(5);
                $a->close();
            });
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $seen[] = $a->read(timeout: 5);
                } catch (SocketClosed) {
                    $seen[] = 'reader';
                }
            });
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->write(str_repeat('w', 65_537));
                } catch (SocketClosed) {
                    $seen[] = 'holding writer';
                }
            });
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->write('x', timeout: 5);
                    $seen[] = 'written';
                } catch (SocketClosed) {
                    $seen[] = 'writer';
                }
            });
        });

        return $seen;
    });
    sort($seen);

    expect($seen)->toBe(['holder', 'holding writer', 'reader', 'writer']);
});

it('frees the write turn when the writer holding it and the writer queued behind it run out of time in the same pass', function (): void {
    [$seen] = Virtual::run(static function (): array {
        [$a, $b] = Loopback::pair();
        $seen = [];
        Scope::open(static function (Scope $scope) use ($a, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->write(str_repeat('w', 65_537), timeout: 5);
                } catch (TimedOut $timedOut) {
                    $seen[] = "holding {$timedOut->operation}";
                }
            });
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->write('x', timeout: 5);
                } catch (TimedOut $timedOut) {
                    $seen[] = "queued {$timedOut->operation}";
                }
            });
        });

        try {
            $a->write('y', timeout: 0);
        } catch (ConnectionLost $lost) {
            $seen[] = $lost->cut ? 'cut short' : 'lost';
        } catch (TimedOut) {
            $seen[] = 'turn still held';
        }

        $seen[] = strlen((string) $b->read(timeout: 0));

        return $seen;
    });

    expect($seen)->toBe(['holding write', 'queued write', 'cut short', 65_536]);
});
