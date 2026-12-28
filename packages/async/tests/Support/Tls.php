<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Internal\Warnings;
use PsrComponents\Async\Io;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Listener;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use RuntimeException;

final class Tls
{
    /**
     * @param resource $stream
     * @param array<string, mixed> $ssl
     */
    public static function serve(mixed $stream, array $ssl, ?int $methods = null): bool
    {
        stream_set_blocking($stream, false);
        stream_set_read_buffer($stream, 0);
        Warnings::collect(static fn(): bool => stream_context_set_options($stream, ['ssl' => $ssl]));
        $until = hrtime(true) + 2_000_000_000;

        for (;;) {
            [$done] = Warnings::collect(static fn(): int|bool => stream_socket_enable_crypto($stream, true, $methods ?? STREAM_CRYPTO_METHOD_TLS_SERVER));

            if ($done !== 0) {
                return $done;
            }

            $left = $until - hrtime(true);

            if ($left <= 0 || !Io::readable($stream, $left / 1_000_000_000)) {
                return false;
            }
        }
    }

    /** @param resource $stream */
    public static function drain(mixed $stream, int $bytes): void
    {
        stream_set_read_buffer($stream, 0);
        $until = hrtime(true) + 2_000_000_000;

        while ($bytes > 0) {
            $read = (string) @fread($stream, min($bytes, 65_536));
            $bytes -= strlen($read);

            if ($read === '' && (feof($stream) || hrtime(true) >= $until || !Io::readable($stream, 1))) {
                throw new RuntimeException("{$bytes} bytes never arrived.");
            }
        }
    }

    /** @return array{Connection, resource} */
    public static function behind(Listener $listener): array
    {
        $raw = stream_socket_client("tcp://127.0.0.1:{$listener->port}", $code, $message, 1, STREAM_CLIENT_CONNECT, stream_context_create());

        if ($raw === false) {
            throw new RuntimeException("Cannot connect to the listener: {$message}");
        }

        return [$listener->accept(timeout: 1) ?? throw new RuntimeException('The listener accepted nothing.'), $raw];
    }

    /**
     * @param array<string, mixed> $ssl
     * @return array{Connection, resource, resource}
     */
    public static function adopted(Scope $scope, TlsClient $tls, array $ssl): array
    {
        [$listener, $port] = self::listen();
        $near = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1, STREAM_CLIENT_CONNECT, stream_context_create());
        $far = self::accept($listener);

        if ($near === false || $far === false) {
            throw new RuntimeException("Cannot connect to 127.0.0.1:{$port}: {$message}");
        }

        $client = Sockets::adopt($near);
        $serving = $scope->spawn(static fn(): bool => self::serve($far, $ssl));
        $client->secure($tls, timeout: 1);

        if ($serving->await() !== true) {
            throw new RuntimeException('The server did not finish its handshake.');
        }

        return [$client, $near, $far];
    }

    public static function stuck(int &$writes): void
    {
        $until = hrtime(true) + 5_000_000_000;
        $seen = -1;
        $since = hrtime(true);

        while (hrtime(true) < $until) {
            if (Watched::count() === 0 || $writes !== $seen) {
                $seen = $writes;
                $since = hrtime(true);
            } elseif (hrtime(true) - $since >= 50_000_000) {
                return;
            }

            Task::sleep(0.005);
        }

        throw new RuntimeException('No write stayed blocked.');
    }

    /** @return array{resource, int} */
    public static function listen(): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create());

        if ($listener === false) {
            throw new RuntimeException("Cannot listen on 127.0.0.1: {$message}");
        }

        stream_set_blocking($listener, false);

        return [$listener, (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1)];
    }

    /**
     * @param resource $listener
     * @return resource|false
     */
    public static function accept(mixed $listener): mixed
    {
        try {
            return Io::readable($listener, 1) ? @stream_socket_accept($listener, 0) : false;
        } finally {
            fclose($listener);
        }
    }

    /**
     * @param array<string, mixed> $ssl
     * @return array{Connection, Task}
     */
    public static function pair(Scope $scope, array $ssl, ?int $methods = null): array
    {
        [$listener, $port] = self::listen();
        $client = Tcp::connect('127.0.0.1', $port, timeout: 1);
        $serving = $scope->spawn(static function () use ($listener, $ssl, $methods): mixed {
            $stream = self::accept($listener);

            return $stream !== false && self::serve($stream, $ssl, $methods) ? $stream : false;
        });

        return [$client, $serving];
    }

    /**
     * @param array<string, mixed> $ssl
     * @return array{Connection, resource, Task, Connection}
     */
    public static function throughRelay(Scope $scope, TlsClient $tls, array $ssl): array
    {
        [$listener, $port] = self::listen();
        $relay = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $relay->port, timeout: 1);
        $leg = $relay->accept(timeout: 1) ?? throw new RuntimeException('The relay accepted nothing.');
        $relay->close();
        $up = Tcp::connect('127.0.0.1', $port, timeout: 1);
        $serving = $scope->spawn(static function () use ($listener, $ssl): mixed {
            $stream = self::accept($listener);

            return $stream !== false && self::serve($stream, $ssl) ? $stream : false;
        });
        $copying = $scope->spawn(static function () use ($leg, $up): void {
            Scope::open(static function (Scope $both) use ($leg, $up): void {
                $both->spawn(static fn() => self::copy($leg, $up));
                $both->spawn(static fn() => self::copy($up, $leg));
            });
        });
        $client->secure($tls, timeout: 1);
        $server = $serving->await();

        if (!is_resource($server)) {
            throw new RuntimeException('The server did not finish its handshake.');
        }

        return [$client, $server, $copying, $leg];
    }

    private static function copy(Connection $from, Connection $to): void
    {
        try {
            while (($bytes = $from->read()) !== '') {
                $to->write((string) $bytes);
            }
        } catch (ConnectionLost|SocketClosed) {
        }

        $to->close();
    }
}
