<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Internal\SelectDriver;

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
