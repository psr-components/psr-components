<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Internal\SelectDriver;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Pairs;

it('refuses a stream stream_select cannot watch', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $streams = [];

    try {
        for ($i = 0; $i < 1_030; ++$i) {
            $streams[] = fopen(__FILE__, 'r');
        }

        $driver = new SelectDriver();
        $waiter = new stdClass();

        expect(fn() => $driver->watch($streams[1_029], false, $waiter))->toThrow(function (DescriptorLimit $error): void {
            expect($error->limit)->toBe(1_024);
        })->and($driver->watching())->toBe(0);

        $driver->watch($streams[0], false, $waiter);

        expect($driver->wait(0))->toBe([$waiter]);
    } finally {
        foreach ($streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }
})->skip(!function_exists('posix_setrlimit'), 'cannot raise the descriptor limit to 1,200');

it('keeps no more streams in memory than stream_select can watch', function (): void {
    $driver = new SelectDriver();
    $waiter = new stdClass();

    for ($i = 0; $i < 1_100; ++$i) {
        $stream = fopen(__FILE__, 'r');
        $driver->watch($stream, false, $waiter);
        $driver->unwatch($stream, false, $waiter);
        fclose($stream);
    }

    $remembered = (fn(): int => count($this->checked))->call($driver);

    expect($remembered)->toBeLessThanOrEqual(1_024)->and($driver->watching())->toBe(0);
});

it('forgets the waiters of a stream it finds closed when nothing else is open', function (): void {
    $driver = new SelectDriver();
    [$a, $peer] = Pairs::sockets();
    [$reader, $writer] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $reader);
    $driver->watch($a, true, $writer);
    fclose($a);

    expect($driver->wait(0))->toBe([])->and($driver->watching())->toBe(0);

    $driver->unwatch($a, false, $reader);
    $driver->unwatch($a, true, $writer);

    expect($driver->watching())->toBe(0)->and($driver->wait(0))->toBe([]);
});

it('forgets the waiters of a closed stream and goes on watching an open one', function (): void {
    $driver = new SelectDriver();
    [$a, $aPeer] = Pairs::sockets();
    [$b, $bPeer] = Pairs::sockets();
    [$reader, $writer, $other] = [new stdClass(), new stdClass(), new stdClass()];
    $driver->watch($a, false, $reader);
    $driver->watch($a, true, $writer);
    $driver->watch($b, false, $other);
    fclose($a);

    expect($driver->wait(0))->toBe([])->and($driver->watching())->toBe(1);

    $driver->unwatch($a, false, $reader);
    $driver->unwatch($a, true, $writer);
    fwrite($bPeer, 'x');

    expect($driver->watching())->toBe(1)->and($driver->wait(0))->toBe([$other])->and($driver->watching())->toBe(0);
});

it('answers null, and warns of nothing, for a stream numbered 1,024 or higher', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $streams = [];

    try {
        for ($i = 0; $i < 1_030; ++$i) {
            $streams[] = fopen(__FILE__, 'r');
        }

        $peer = $streams[] = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
        $client = $streams[] = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
        $driver = new SelectDriver();
        [$answer, $warnings] = Handled::warnings(static fn(): ?bool => $driver->readable($client));

        expect([$answer, $warnings])->toBe([null, []]);
    } finally {
        foreach ($streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }
})->skip(!function_exists('posix_setrlimit'), 'cannot raise the descriptor limit to 1,200');

it('cannot tell whether a wait saw an error', function (): void {
    $driver = new SelectDriver();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([$waiter])->and($driver->flagged($a))->toBeNull();
});
