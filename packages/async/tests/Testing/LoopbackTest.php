<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Testing\Loopback;
use PsrComponents\Async\Tests\Support\Virtual;

it('times out a read on the clock of the runtime, with no real time passing', function (): void {
    $began = hrtime(true);
    [$read, $clock] = Virtual::run(static function (): ?string {
        [$a, $b] = Loopback::pair();

        return $a->read(timeout: 3_600);
    });

    expect($read)->toBeNull()
        ->and(Virtual::elapsed($clock))->toBe(3_600.0)
        ->and(hrtime(true) - $began)->toBeLessThan(1_000_000_000);
});

it('makes a write wait for room and times it out on the clock', function (): void {
    [$caught, $clock] = Virtual::run(static function (): array {
        [$a, $b] = Loopback::pair(4);

        try {
            $a->write('abcdefgh', timeout: 5);
        } catch (TimedOut $timedOut) {
            return [$timedOut->operation, $timedOut->seconds, $b->read()];
        }

        return [];
    });

    expect($caught)->toBe(['write', 5.0, 'abcd'])->and(Virtual::elapsed($clock))->toBe(5.0);
});

it('times writeSome out on the clock of the runtime and returns 0, with no real time passing', function (): void {
    $began = hrtime(true);
    [[$result, $refused], $clock] = Virtual::run(static function (): array {
        [$a, $b] = Loopback::pair(1);
        $a->write('f');
        $result = $a->writeSome('x', timeout: 5);

        try {
            $a->write('z', timeout: 0);
        } catch (InvalidOption $refusal) {
            return [$result, $refusal->option];
        }

        return [$result, null];
    });

    expect($result)->toBe(0)
        ->and($refused)->toBe('bytes')
        ->and(Virtual::elapsed($clock))->toBe(5.0)
        ->and(hrtime(true) - $began)->toBeLessThan(1_000_000_000);
});

it('owes the bytes of a writeSome cancelled while it waited for room, as TLS would', function (): void {
    [$seen] = Virtual::run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$a, $b] = Loopback::pair(1);
        $a->write('f');
        $writer = $scope->spawn(static fn(): int => $a->writeSome('x'));
        Task::pass();
        $writer->cancel();
        $seen = [];

        try {
            $writer->await();
        } catch (Cancelled) {
            $seen[] = 'cancelled';
        }

        try {
            $a->writeSome('z', timeout: 0);
        } catch (InvalidOption $refused) {
            $seen[] = $refused->option;
        }

        $reading = $scope->spawn(static fn(): string => $b->read() . $b->read() . $b->read());
        $a->write('xz');
        $seen[] = $reading->await();

        return $seen;
    }));

    expect($seen)->toBe(['cancelled', 'bytes', 'fxz']);
});

it('names its ends loopback:a and loopback:b, each the other\'s remote', function (): void {
    [$a, $b] = Loopback::pair();

    expect([$a->local, $a->remote, $b->local, $b->remote])->toBe(['loopback:a', 'loopback:b', 'loopback:b', 'loopback:a']);
});

it('refuses a buffer below 1', function (int $buffer): void {
    expect(static fn() => Loopback::pair($buffer))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('buffer');
    });
})->with([0, -1]);

it('throws Deadlock from a read that nothing can wake', function (): void {
    expect(static fn() => new Runtime()->run(static function (): void {
        [$a, $b] = Loopback::pair();
        $a->read();
    }))->toThrow(Deadlock::class);
});

it('resets the other end when it closes with bytes unread, after the other end has read what was sent to it', function (): void {
    [$a, $b] = Loopback::pair();
    $a->write('to b');
    $b->write('to a');
    $a->close();

    expect($b->read())->toBe('to b')
        ->and(static fn() => $b->read())->toThrow(static function (ConnectionLost $lost): void {
            expect($lost->remote)->toBe('loopback:a')->and($lost->cut)->toBeFalse();
        })
        ->and(static fn() => $b->read())->toThrow(ConnectionLost::class)
        ->and(static fn() => $b->write('x'))->toThrow(ConnectionLost::class);
});

it('opens no descriptor', function (): void {
    $before = count(get_resources('stream'));
    $pair = Loopback::pair();

    expect(count(get_resources('stream')))->toBe($before)->and($pair)->toHaveCount(2);
});

it('times out a write that offers the owed bytes when the connection takes none of them, and leaves them owed and the connection writing', function (): void {
    [$seen] = Virtual::run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$a, $b] = Loopback::pair(1);
        $a->write('f');
        $seen = [$a->writeSome('x', timeout: 0)];

        try {
            $a->write('xz', timeout: 5);
        } catch (TimedOut $timedOut) {
            $seen[] = $timedOut->operation;
        }

        try {
            $a->writeSome('q', timeout: 0);
        } catch (InvalidOption $refused) {
            $seen[] = $refused->option;
        }

        $reading = $scope->spawn(static fn(): string => $b->read() . $b->read() . $b->read());
        $a->write('xy');
        $seen[] = $reading->await();

        return $seen;
    }));

    expect($seen)->toBe([0, 'write', 'bytes', 'fxy']);
});
