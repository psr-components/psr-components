<?php

declare(strict_types=1);

use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Sockets;

it('throws DescriptorLimit from the first read that has to wait on stream_select, and not from one that does not', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $files = [];

    try {
        for ($i = 0; $i < 1_030; ++$i) {
            $files[] = fopen(__FILE__, 'r');
        }

        new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static function (): void {
            [$a, $b] = Sockets::pair();
            $b->write('ready');

            expect($a->read())->toBe('ready')
                ->and($a->read(timeout: 0))->toBeNull()
                ->and(static fn() => $a->read(timeout: 0.01))->toThrow(static function (DescriptorLimit $error): void {
                    expect($error->limit)->toBe(1_024);
                });
        });
    } finally {
        array_map(fclose(...), array_filter($files, is_resource(...)));
        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }
})->skip(!function_exists('posix_setrlimit'), 'cannot raise the descriptor limit to 1,200');

it('throws ConnectionLost when the peer resets the connection, and from then on', function (Closure $run): void {
    $run(static function (): void {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        expect($listener)->not->toBeFalse();
        $client = stream_socket_client('tcp://' . stream_socket_get_name($listener, false));
        $server = stream_socket_accept($listener, 5);
        fclose($listener);
        expect($client)->not->toBeFalse()->and($server)->not->toBeFalse();
        $a = Sockets::adopt($client);
        $a->write('unread');
        expect(Sockets::arrived($server, 'unread'))->toBeTrue();
        fclose($server);

        expect(static fn() => $a->read())->toThrow(static function (ConnectionLost $lost) use ($a): void {
            expect($lost->remote)->toBe($a->remote)->and($lost->cut)->toBeFalse();
        })
            ->and(static fn() => $a->read())->toThrow(ConnectionLost::class);
    });
})->with(Backends::runners());
