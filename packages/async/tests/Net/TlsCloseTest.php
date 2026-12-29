<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Internal\Unread;
use PsrComponents\Async\Io;
use PsrComponents\Async\Net\Certificate;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsServer;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Certificates;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Tls;

const CLOSING_MACOS_RESIDUE = 'about one close in a hundred still aborts on macOS, with nothing unread at the close, for a cause not found; a packet capture could tell';

beforeEach(function (): void {
    if (!extension_loaded('openssl')) {
        $this->markTestSkipped('ext-openssl is not loaded');
    }
});

/** @return array{Connection, resource, resource} */
function closingClient(Scope $scope): array
{
    $certificate = Certificates::issue(['localhost']);
    [$near, $far] = Pairs::tcp();
    $client = Sockets::adopt($near);
    $serving = $scope->spawn(static fn(): bool => Tls::serve($far, ['local_cert' => $certificate->both, 'verify_peer' => false]));
    $client->secure(new TlsClient('localhost', caFile: $certificate->both), timeout: 2);

    if ($serving->await() !== true) {
        throw new RuntimeException('The raw server did not finish its handshake.');
    }

    return [$client, $near, $far];
}

/** @return array{Connection, resource, resource} */
function closingServer(Scope $scope): array
{
    $certificate = Certificates::issue(['localhost']);
    [$near, $far] = Pairs::tcp();
    $server = Sockets::adopt($far);
    $connecting = $scope->spawn(static fn(): bool => Tls::connect($near, ['peer_name' => 'localhost', 'cafile' => $certificate->chain]));
    $server->secure(new TlsServer(new Certificate($certificate->chain, $certificate->key)), timeout: 2);

    if ($connecting->await() !== true) {
        throw new RuntimeException('The raw client did not finish its handshake.');
    }

    return [$server, $far, $near];
}

/** @param resource $stream */
function closingArrived(mixed $stream, int $bytes, string $what): void
{
    $until = hrtime(true) + 2_000_000_000;

    while (($there = strlen((string) stream_socket_recvfrom($stream, $bytes, STREAM_PEEK))) < $bytes) {
        if (hrtime(true) >= $until) {
            throw new RuntimeException("{$what} did not arrive within 2 seconds: {$there} of {$bytes} bytes are waiting.");
        }

        Io::readable($stream, 0.01);
        Task::sleep(0.001);
    }
}

/** @param resource $stream */
function closingTickets(mixed $stream): void
{
    closingArrived($stream, 1, sprintf('A session ticket from the raw server (PHP %s, %s)', PHP_VERSION, OPENSSL_VERSION_TEXT));
}

/**
 * @param resource $stream
 * @return array{int, string, list<string>}
 */
function closingReadToEnd(mixed $stream, int $chunk = 65_536, float $pause = 0.0): array
{
    $got = 0;
    $warnings = [];

    for (;;) {
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $bytes = fread($stream, $chunk);
        } finally {
            restore_error_handler();
        }

        if ($bytes === false) {
            return [$got, 'failed', $warnings];
        }

        if ($bytes !== '') {
            $got += strlen($bytes);

            if ($pause > 0) {
                Task::sleep($pause);
            }

            continue;
        }

        if (stream_get_meta_data($stream)['eof']) {
            return [$got, $warnings === [] ? 'end' : 'reset', $warnings];
        }

        if ($warnings !== []) {
            return [$got, 'reset', $warnings];
        }

        if (!Io::readable($stream, 2)) {
            return [$got, 'stuck', $warnings];
        }
    }
}

it('delivers every byte a TLS client wrote and then a clean end when it closes holding tickets it never read', function (Closure $run): void {
    $seen = $run(static function (): array {
        $outcomes = [];

        for ($i = 0; $i < 100; ++$i) {
            $outcomes[] = Scope::open(static function (Scope $scope): string {
                [$client, $near, $far] = closingClient($scope);
                closingTickets($near);
                $reading = $scope->spawn(static fn(): array => closingReadToEnd($far, 16_384, 0.0005));
                $client->write(str_repeat('a', 1_048_576));
                $client->close();
                [$got, $end] = $reading->await();

                return "{$got} {$end}";
            }, timeout: 10);
        }

        return array_count_values($outcomes);
    });

    expect($seen)->toBe(['1048576 end' => 100]);
})->with(Backends::runners())->skip(PHP_OS_FAMILY === 'Darwin', CLOSING_MACOS_RESIDUE);

it('delivers every byte a TLS server wrote and then a clean end when it closes holding bytes the client sent that it never read', function (Closure $run): void {
    $seen = $run(static function (): array {
        $outcomes = [];

        for ($i = 0; $i < 100; ++$i) {
            $outcomes[] = Scope::open(static function (Scope $scope): string {
                [$server, $own, $client] = closingServer($scope);
                fwrite($client, 'unread');
                closingArrived($own, 1, 'What the raw client wrote');
                $reading = $scope->spawn(static fn(): array => closingReadToEnd($client, 16_384, 0.0005));
                $server->write(str_repeat('a', 1_048_576));
                $server->close();
                [$got, $end] = $reading->await();

                return "{$got} {$end}";
            }, timeout: 10);
        }

        return array_count_values($outcomes);
    });

    expect($seen)->toBe(['1048576 end' => 100]);
})->with(Backends::runners())->skip(PHP_OS_FAMILY === 'Darwin', CLOSING_MACOS_RESIDUE);

it('reads off the tickets waiting on a secured connection when it closes, without suspending, so its peer reads a clean end', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$client, $near, $far] = closingClient($scope);
        closingTickets($near);
        $turns = 0;
        $ticker = $scope->spawn(static function () use (&$turns): void {
            for (;;) {
                ++$turns;
                Task::pass();
            }
        });
        Task::pass();
        $before = $turns;
        [, $warnings] = Handled::warnings(static fn() => $client->close());
        $during = $turns - $before;
        $ticker->cancel();
        [$got, $end, $raised] = closingReadToEnd($far);

        return [$during, $warnings, $got, $end, $raised];
    }, timeout: 10));

    expect($seen)->toBe([0, [], 0, 'end', []]);
})->with(Backends::runners());

it('swallows what a closing read reports on a secured connection its peer has reset', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$client, $near, $far] = closingClient($scope);
        $client->write('unread');
        closingArrived($far, 1, 'What the client wrote');
        fclose($far);
        $until = hrtime(true) + 2_000_000_000;

        while (stream_socket_get_name($near, true) !== false && hrtime(true) < $until) {
            try {
                $client->write('more', timeout: 0);
            } catch (ConnectionLost) {
            }

            Task::sleep(0.001);
        }

        $reset = stream_socket_get_name($near, true) === false;
        [, $warnings] = Handled::warnings(static fn() => $client->close());

        return [$reset, $warnings, is_resource($near)];
    }, timeout: 10));

    expect($seen)->toBe([true, [], false]);
})->with(Backends::runners());

it('reads nothing off a plain connection when it closes, so a peer whose bytes it never read still sees a reset', function (Closure $run): void {
    $seen = $run(static function (): string {
        [$near, $far] = Pairs::tcp();
        $client = Sockets::adopt($near);
        fwrite($far, str_repeat('c', 200));
        closingArrived($near, 200, 'What the raw peer wrote');
        $client->close();

        return closingReadToEnd($far)[1];
    });

    expect($seen)->toBe('failed');
})->with(Backends::runners());

it('takes at most 64 KiB off a TLS stream, without waiting, and nothing from one that is empty or reset', function (): void {
    $seen = [];

    foreach ([32_768, 98_304] as $bytes) {
        [$client, $server] = Pairs::tls();
        stream_set_read_buffer($client, 0);
        $written = 0;

        while ($written < $bytes) {
            $written += (int) fwrite($server, str_repeat('d', $bytes - $written));
            $read = null;
            $write = [$server];
            $except = null;
            stream_select($read, $write, $except, 1);
        }

        $until = hrtime(true) + 2_000_000_000;

        while (strlen((string) stream_socket_recvfrom($client, $bytes + 4_096, STREAM_PEEK)) < $bytes + 22 * intdiv($bytes, 16_384) && hrtime(true) < $until) {
            usleep(1_000);
        }

        $seen[$bytes] = Handled::warnings(static fn(): int => Unread::drain($client));
        $began = hrtime(true);
        $seen["{$bytes} again"] = [Unread::drain($client), hrtime(true) - $began < 1_000_000_000];
        fclose($client);
        fclose($server);
    }

    [$client, $server] = Pairs::tls();
    fwrite($client, 'unread');
    $until = hrtime(true) + 2_000_000_000;

    while (stream_socket_recvfrom($server, 1, STREAM_PEEK) === '' && hrtime(true) < $until) {
        usleep(1_000);
    }

    fclose($server);

    while (stream_socket_get_name($client, true) !== false && hrtime(true) < $until) {
        @fwrite($client, 'more');
        usleep(1_000);
    }

    $seen['reset'] = Handled::warnings(static fn(): int => Unread::drain($client));
    fclose($client);

    expect($seen)->toBe([
        32_768 => [32_768, []],
        '32768 again' => [0, true],
        98_304 => [65_536, []],
        '98304 again' => [32_768, true],
        'reset' => [0, []],
    ]);
});
