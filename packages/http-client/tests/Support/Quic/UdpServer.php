<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Closure;
use PsrComponents\Async\Io;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tls;
use RuntimeException;

final class UdpServer
{
    public const string HOST = '127.0.0.1';

    public const float IDLE_SECONDS = 0.05;

    private const int MAX_DATAGRAM = 65_527;

    private const float POLL_SECONDS = 0.005;

    public readonly int $port;

    private static bool $probing = true;

    /** @var resource */
    private $socket;

    private string $peer = '';

    private ?Task $task = null;

    /** @var array<string, TestServer> */
    private array $peers = [];

    /** @var array<string, string> */
    private array $origins = [];

    private ?int $due = null;

    private ?int $answerFrom = null;

    /**
     * @param (Closure(TestServer, int): ?int)|null $hook
     * @param (Closure(): TestServer)|null $accept
     */
    private function __construct(public readonly TestServer $server, private readonly ?Closure $hook = null, private readonly ?Closure $accept = null, int $port = 0, private readonly int $delayMs = 0, private bool $stallHandshake = false, private readonly bool $blackHole = false, string $host = self::HOST)
    {
        $this->socket = self::bind($host, $port);
        $this->port = self::port($this->socket);
        stream_set_blocking($this->socket, false);
    }

    /**
     * @param (Closure(TestServer, int): ?int)|null $hook
     * @param (Closure(): TestServer)|null $accept
     */
    public static function start(?TestServer $server = null, ?Closure $hook = null, ?Closure $accept = null, int $port = 0, int $delayMs = 0, bool $stallHandshake = false, bool $blackHole = false, string $host = self::HOST): self
    {
        $udp = new self($server ?? self::testServer(), $hook, $accept, $port, $delayMs, $stallHandshake, $blackHole, $host);
        $udp->task = Tasks::spawn($udp->serve(...));

        return $udp;
    }

    /** @param (Closure(TransportParameters): TransportParameters)|null $parameters */
    public static function testServer(?Closure $parameters = null): TestServer
    {
        return new TestServer(new Tls13Server(ipAddress: true), parameters: $parameters);
    }

    public static function closedPort(): int
    {
        for ($port = 1; $port < 1024; ++$port) {
            if (self::refuses($port)) {
                return $port;
            }
        }

        throw new RuntimeException('No UDP port below 1024 on 127.0.0.1 answers a datagram with ICMP port unreachable; free one for the closed-port tests.');
    }

    public static function bindable(string $host): bool
    {
        [$socket] = Quietly::run(static fn(): mixed => stream_socket_server('udp://' . $host . ':0', $code, $message, STREAM_SERVER_BIND));

        return is_resource($socket) && fclose($socket);
    }

    /** @param Closure(): bool $condition */
    public static function eventually(Closure $condition, float $seconds = 5.0): bool
    {
        $deadline = Deadline::in($seconds);

        while (!$condition()) {
            if ($deadline->passed()) {
                return false;
            }

            Task::sleep(self::POLL_SECONDS);
        }

        return true;
    }

    /**
     * @param Closure(string, int, Tls, list<string>): QuicConnection $implementation
     * @param list<string> $alpn
     */
    public function connect(Closure $implementation, ?Tls $tls = null, array $alpn = ['h3']): QuicConnection
    {
        return $implementation(self::HOST, $this->port, $tls ?? new Tls(caFile: Certificates::authority()['caFile']), $alpn);
    }

    public function deliver(string $datagram): void
    {
        stream_socket_sendto($this->socket, $datagram, 0, $this->peer);
    }

    /**
     * @return array<string, Closure(): mixed>
     */
    public static function calls(QuicConnection $connection, int $id): array
    {
        return [
            'process' => $connection->process(...),
            'nextTimer' => $connection->nextTimer(...),
            'established' => $connection->established(...),
            'alpn' => $connection->alpn(...),
            'openBidirectional' => $connection->openBidirectional(...),
            'openUnidirectional' => $connection->openUnidirectional(...),
            'write' => static fn(): int => $connection->write($id, 'x'),
            'writable' => static fn(): int => $connection->writable($id),
            'read' => static fn(): string => $connection->read($id),
            'finished' => static fn(): bool => $connection->finished($id),
            'incoming' => $connection->incoming(...),
            'resetReceived' => static fn(): ?int => $connection->resetReceived($id),
            'resetFinalSize' => static fn(): ?int => $connection->resetFinalSize($id),
            'stopReceived' => static fn(): ?int => $connection->stopReceived($id),
            'reset' => static fn() => $connection->reset($id, 1),
            'stop' => static fn() => $connection->stop($id, 1),
        ];
    }

    /**
     * @param array<string, Closure(): mixed> $calls
     *
     * @return array<string, mixed>
     */
    public static function outcomes(array $calls): array
    {
        $outcomes = [];

        foreach ($calls as $name => $call) {
            try {
                $outcomes[$name] = $call();
            } catch (Failure $failure) {
                $outcomes[$name] = $failure;
            }
        }

        return $outcomes;
    }

    public function stop(): void
    {
        $this->task?->cancel();

        fclose($this->socket);
    }

    public function restart(): void
    {
        $this->socket = self::bind(self::HOST, $this->port);
        stream_set_blocking($this->socket, false);
        $this->stallHandshake = false;
        $this->task = Tasks::spawn($this->serve(...));
    }

    public static function refuse(QuicConnection $connection): bool
    {
        $socket = ClientSocket::of($connection);

        for ($attempt = 0; $attempt < 10; ++$attempt) {
            [$sent] = Quietly::run(static fn(): int|false => stream_socket_sendto($socket, "\x00"));

            if ($sent !== 1) {
                continue;
            }

            $read = [$socket];
            $write = null;
            $except = null;

            if (stream_select($read, $write, $except, 0, 100_000) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     *
     * @param Closure(TestServer, int): T $action
     *
     * @return T
     */
    public function act(Closure $action): mixed
    {
        $result = $action($this->server, hrtime(true));
        $this->flush($this->server, $this->peer);

        return $result;
    }

    private function serve(): void
    {
        for (;;) {
            $socket = $this->socket;
            $timers = array_filter([...array_map(static fn(TestServer $server): ?int => $server->timer(), $this->servers()), $this->due], \is_int(...));
            $timer = $timers === [] ? null : min($timers);

            Io::readable($socket, $timer === null ? self::IDLE_SECONDS : (float) max(0, $timer - hrtime(true)) / 1e9);

            if (!\is_resource($socket)) {
                return;
            }

            $now = hrtime(true);

            while (\is_string($datagram = stream_socket_recvfrom($this->socket, self::MAX_DATAGRAM, 0, $peer))) {
                $this->answerFrom ??= $now + $this->delayMs * 1_000_000;

                if ($now < $this->answerFrom) {
                    continue;
                }

                $this->peer = (string) $peer;
                $this->serverFor($this->peer, $datagram)->receive($datagram, $now);
            }

            $this->due = null;

            foreach ($this->servers() as $peer => $server) {
                $server->expire($now);

                if ($this->blackHole && $server->complete) {
                    $this->flush($server, $peer);
                    $server->silent = true;
                }

                $due = $this->hook === null ? null : ($this->hook)($server, $now);

                if (\is_int($due)) {
                    $this->due = min($this->due ?? $due, $due);
                }

                $this->flush($server, $peer);
            }
        }
    }

    /** @return array<string, TestServer> */
    private function servers(): array
    {
        return $this->accept === null ? [$this->peer => $this->server] : $this->peers;
    }

    private function serverFor(string $peer, string $datagram): TestServer
    {
        if ($this->accept === null) {
            return $this->server;
        }

        [$type, $dcid] = Packets::peek($datagram, \strlen(TestServer::SCID)) ?? [null, ''];

        if (!isset($this->peers[$peer])) {
            $this->origins[$peer] = $dcid;

            return $this->peers[$peer] = $this->peers === [] ? $this->server : ($this->accept)();
        }

        if ($type === PacketType::Initial && $dcid !== TestServer::SCID && $dcid !== $this->origins[$peer]) {
            $this->origins[$peer] = $dcid;

            return $this->peers[$peer] = ($this->accept)();
        }

        return $this->peers[$peer];
    }

    private function flush(TestServer $server, string $peer): void
    {
        while (($datagram = $server->transmit(hrtime(true))) !== null) {
            $datagram = $this->stallHandshake ? implode('', array_filter(Packets::split($datagram, \strlen(TestServer::SCID)), static fn(string $packet): bool => (Packets::peek($packet, \strlen(TestServer::SCID))[0] ?? null) === PacketType::Initial)) : $datagram;

            if ($datagram !== '') {
                stream_socket_sendto($this->socket, $datagram, 0, $peer);
            }
        }
    }

    private static function refuses(int $port, int $microseconds = 500_000): bool
    {
        $socket = stream_socket_client('udp://' . self::HOST . ':' . $port) ?: throw new RuntimeException(\sprintf('The closed-port probe could not open a UDP socket to port %d.', $port));
        stream_set_blocking($socket, false);
        Quietly::run(static fn(): int|false => stream_socket_sendto($socket, "\x00"));
        $read = [$socket];
        $write = null;
        $except = null;
        $ready = stream_select($read, $write, $except, 0, $microseconds);
        [$received] = Quietly::run(static fn(): string|false => stream_socket_recvfrom($socket, 1));
        fclose($socket);

        return $ready === 1 && $received === false;
    }

    /** @return resource */
    private static function bind(string $host, int $port)
    {
        if ($port !== 0 || $host !== self::HOST || !self::$probing) {
            return self::open($host, $port);
        }

        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $candidate = self::open($host, 0);
            $free = self::port($candidate);
            fclose($candidate);

            if (self::refuses($free, 100_000)) {
                return self::open($host, $free);
            }
        }

        self::$probing = false;

        return self::open($host, 0);
    }

    /** @return resource */
    private static function open(string $host, int $port)
    {
        return stream_socket_server('udp://' . $host . ':' . $port, $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException(\sprintf('The test UDP server could not bind: %s', $message));
    }

    /** @param resource $socket */
    private static function port($socket): int
    {
        $name = (string) stream_socket_get_name($socket, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
