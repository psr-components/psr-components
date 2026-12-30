<?php

declare(strict_types=1);

use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\ScriptedOperations;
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

it('owes the bytes of a writeSome that another failure ends after it tried to write, so the connection is never left neither cut nor owing', function (Closure $run): void {
    [$thrown, $refused, $received] = $run(static function (): array {
        [$near, $far] = Pairs::sockets();
        $via = new ScriptedOperations(new StreamOperations(), []);
        $client = new Connection(new Socket($via, $near, 'near', 'far'));
        $peer = Sockets::adopt($far);
        $via->writing = static function (Socket $socket): never {
            $socket->cut = true;

            throw new RuntimeException('failed after OpenSSL took a record');
        };
        $thrown = null;

        try {
            $client->writeSome('abc');
        } catch (RuntimeException $failed) {
            $thrown = $failed->getMessage();
        }

        $via->writing = null;
        $refused = null;

        try {
            $client->writeSome('zzz', timeout: 0);
        } catch (InvalidOption $refusal) {
            $refused = $refusal->option;
        }

        $client->write('abcd');

        return [$thrown, $refused, Sockets::receive($peer, 4)];
    });

    expect($thrown)->toBe('failed after OpenSSL took a record')
        ->and($refused)->toBe('bytes')
        ->and($received)->toBe('abcd');
})->with(Backends::runners());
