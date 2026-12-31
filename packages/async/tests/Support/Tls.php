<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TlsFailed;
use PsrComponents\Async\Internal\Warnings;
use PsrComponents\Async\Io;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Listener;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Async\Net\TlsServer;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use RuntimeException;
use Socket;
use Throwable;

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

    /**
     * @param resource $stream
     * @param array<string, mixed> $ssl
     */
    public static function connect(mixed $stream, array $ssl, ?int $methods = null): bool
    {
        stream_set_blocking($stream, false);
        Warnings::collect(static fn(): bool => stream_context_set_options($stream, ['ssl' => $ssl]));
        $until = hrtime(true) + 2_000_000_000;

        for (;;) {
            [$done] = Warnings::collect(static fn(): int|bool => stream_socket_enable_crypto($stream, true, $methods ?? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));

            if ($done !== 0) {
                return $done;
            }

            $left = $until - hrtime(true);

            if ($left <= 0 || !Io::readable($stream, $left / 1_000_000_000)) {
                return false;
            }
        }
    }

    /** @param array<string, mixed> $ssl */
    public static function serves(Scope $scope, array $ssl, int $methods): bool
    {
        [$listener, $port] = self::listen();
        $raw = self::dial($port);
        $far = self::accept($listener);

        if ($far === false) {
            throw new RuntimeException('The listener accepted nothing.');
        }

        $serving = $scope->spawn(static fn(): bool => self::serve($far, $ssl, $methods));
        $willing = self::connect($raw, ['verify_peer' => false, 'verify_peer_name' => false, 'ciphers' => $ssl['ciphers'] ?? 'DEFAULT'], $methods === STREAM_CRYPTO_METHOD_TLSv1_1_SERVER ? STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT : STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT);

        if (!$willing) {
            fclose($raw);
        }

        $served = $serving->await();

        if (is_resource($raw)) {
            fclose($raw);
        }

        fclose($far);

        return $willing && $served;
    }

    /** @return resource */
    public static function dial(int $port): mixed
    {
        $raw = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1, STREAM_CLIENT_CONNECT, stream_context_create());

        if ($raw === false) {
            throw new RuntimeException("Cannot connect to 127.0.0.1:{$port}: {$message}");
        }

        stream_set_blocking($raw, false);

        return $raw;
    }

    public static function relay(Scope $scope, int $to, int $hold = 0, float $pause = 0.0, bool $split = false): Listener
    {
        $relay = Tcp::listen('127.0.0.1', 0);
        $scope->spawn(static function () use ($relay, $to, $hold, $pause, $split): void {
            $leg = $relay->accept(timeout: 2);
            $relay->close();

            if (!$leg instanceof Connection) {
                return;
            }

            $up = Tcp::connect('127.0.0.1', $to, timeout: 2);
            Scope::open(static function (Scope $both) use ($leg, $up, $hold, $pause, $split): void {
                $both->spawn(static fn() => self::copy($leg, $up, $hold, $pause, $split));
                $both->spawn(static fn() => self::copy($up, $leg));
            });
        });

        return $relay;
    }

    /**
     * @param array<string, mixed> $ssl
     * @return array{bool, TlsInfo|TlsFailed|null, resource, Connection}
     */
    public static function against(Scope $scope, TlsServer $tls, array $ssl, ?int $methods = null): array
    {
        $listener = Tcp::listen('127.0.0.1', 0);
        $raw = self::dial((int) $listener->port);
        $server = $listener->accept(timeout: 1) ?? throw new RuntimeException('The listener accepted nothing.');
        $listener->close();
        $serving = $scope->spawn(static function () use ($server, $tls): TlsInfo|TlsFailed|null {
            try {
                $server->secure($tls, timeout: 2);

                return $server->tls;
            } catch (TlsFailed $failed) {
                return $failed;
            }
        });
        $client = self::connect($raw, $ssl, $methods);

        return [$client, $serving->await(), $raw, $server];
    }

    /**
     * @param Closure(resource, Connection, Task): mixed $meanwhile
     */
    public static function failing(Scope $scope, TlsServer $tls, float $timeout, Closure $meanwhile): ?Throwable
    {
        $listener = Tcp::listen('127.0.0.1', 0);
        $raw = self::dial((int) $listener->port);
        $server = $listener->accept(timeout: 1) ?? throw new RuntimeException('The listener accepted nothing.');
        $listener->close();
        $thrown = null;
        $securing = $scope->spawn(static function () use ($server, $tls, $timeout, &$thrown): void {
            try {
                $server->secure($tls, timeout: $timeout);
            } catch (Throwable $thrown) {
            }
        });
        $meanwhile($raw, $server, $securing);

        try {
            $securing->await();
        } catch (Cancelled) {
        }

        $server->close();

        return $thrown;
    }

    /** @param resource $stream */
    public static function hello(mixed $stream, string $name, string $caFile): void
    {
        stream_context_set_options($stream, ['ssl' => ['peer_name' => $name, 'cafile' => $caFile]]);
        Warnings::collect(static fn(): int|bool => stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
    }

    public static function closed(Connection $connection): bool
    {
        try {
            $connection->read(timeout: 0);
        } catch (SocketClosed) {
            return true;
        }

        return false;
    }

    public static function parked(): void
    {
        $until = hrtime(true) + 1_000_000_000;

        while (Watched::count() === 0 && hrtime(true) < $until) {
            Task::sleep(0.001);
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
    public static function adopted(Scope $scope, TlsClient $tls, array $ssl, int $buffers = 0): array
    {
        [$listener, $port] = self::listen();

        if ($buffers > 0) {
            self::shrink($listener, SO_RCVBUF, $buffers);
        }

        $near = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1, STREAM_CLIENT_CONNECT, stream_context_create());
        $far = self::accept($listener);

        if ($near === false || $far === false) {
            throw new RuntimeException("Cannot connect to 127.0.0.1:{$port}: {$message}");
        }

        if ($buffers > 0) {
            self::shrink($near, SO_SNDBUF, $buffers);
            self::shrink($far, SO_RCVBUF, $buffers);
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

    private static function copy(Connection $from, Connection $to, int $hold = 0, float $pause = 0.0, bool $split = false): void
    {
        try {
            if ($split) {
                $to->write(self::split($from));
            }

            $held = '';

            while (strlen($held) < $hold && ($bytes = $from->read()) !== '') {
                $held .= $bytes;
            }

            if ($held !== '') {
                $to->write(substr($held, 0, $hold));
                Task::sleep($pause);
                $to->write(substr($held, $hold));
            }

            while (($bytes = $from->read()) !== '') {
                $to->write((string) $bytes);
            }
        } catch (ConnectionLost|SocketClosed) {
        }

        $to->close();
    }

    private static function split(Connection $from): string
    {
        $record = '';

        while (strlen($record) < 5 || strlen($record) < 5 + (int) unpack('n', $record, 3)[1]) {
            $bytes = (string) $from->read();

            if ($bytes === '') {
                return $record;
            }

            $record .= $bytes;
        }

        $length = (int) unpack('n', $record, 3)[1];
        $half = intdiv($length, 2);
        $header = substr($record, 0, 3);

        return $header . pack('n', $half) . substr($record, 5, $half) . $header . pack('n', $length - $half) . substr($record, 5 + $half);
    }

    /** @param resource $stream */
    private static function shrink(mixed $stream, int $buffer, int $bytes): void
    {
        $socket = socket_import_stream($stream);

        if (!$socket instanceof Socket) {
            throw new RuntimeException('Cannot shrink the socket buffers.');
        }

        foreach ([$bytes, intdiv($bytes, 2)] as $asked) {
            if (socket_get_option($socket, SOL_SOCKET, $buffer) !== $bytes) {
                socket_set_option($socket, SOL_SOCKET, $buffer, $asked);
            }
        }

        if (socket_get_option($socket, SOL_SOCKET, $buffer) !== $bytes) {
            throw new RuntimeException('Cannot shrink the socket buffers.');
        }
    }
}
