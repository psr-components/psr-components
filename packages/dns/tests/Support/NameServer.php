<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

use Closure;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Listener;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Scope;
use PsrComponents\Dns\Internal\Decoder;
use PsrComponents\Dns\Internal\Malformed;

final class NameServer
{
    public readonly string $server;

    /** @var list<Query> */
    public array $asked = [];

    public int $connections = 0;

    public int $ended = 0;

    /** @param Closure(Query): (string|list<string>|Closure|null) $script */
    private function __construct(string $address, public readonly int $port, private readonly Closure $script)
    {
        $this->server = (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':' . $port;
    }

    /**
     * @template T
     * @param Closure(Query): (string|list<string>|Closure|null) $script
     * @param Closure(self): T $body
     * @return T
     */
    public static function serve(Closure $script, Closure $body, string $address = '127.0.0.1', int $port = 0, ?Listener $listener = null): mixed
    {
        return Scope::open(static function (Scope $scope) use ($script, $body, $address, $port, $listener): mixed {
            [$listener, $udp] = $listener instanceof Listener ? [$listener, Udp::bind($address, (int) $listener->port)] : self::bind($address, $port);
            $server = new self($address, (int) $listener->port, $script);
            $scope->spawn(static function () use ($server, $udp): void {
                $server->datagrams($udp);
            });
            $scope->spawn(static function () use ($server, $scope, $listener): void {
                $server->streams($scope, $listener);
            });

            try {
                return $body($server);
            } finally {
                $scope->cancel();
                $udp->close();
                $listener->close();
            }
        }, timeout: 10);
    }

    public static function reserve(string $address = '127.0.0.1'): Listener
    {
        [$listener, $udp] = self::bind($address, 0);
        $udp->close();

        return $listener;
    }

    /** @return array{Listener, Udp} */
    private static function bind(string $address, int $port): array
    {
        for ($tries = 1; ; ++$tries) {
            $listener = Tcp::listen($address, $port);

            try {
                return [$listener, Udp::bind($address, (int) $listener->port)];
            } catch (ListenFailed $failed) {
                $listener->close();

                if ($tries === 10 || $port !== 0) {
                    throw $failed;
                }
            }
        }
    }

    private function datagrams(Udp $udp): void
    {
        while (($received = $udp->receiveFrom()) !== null) {
            [$bytes, $from] = $received;
            $query = $this->query('udp', 0, $bytes);

            if (!$query instanceof Query) {
                continue;
            }

            $answer = ($this->script)($query);

            if ($answer instanceof Closure) {
                $answer($udp, $from);

                continue;
            }

            foreach ((array) $answer as $datagram) {
                $udp->send($datagram, $from);
            }
        }
    }

    private function streams(Scope $scope, Listener $listener): void
    {
        while (($connection = $listener->accept()) instanceof Connection) {
            $number = ++$this->connections;
            $scope->spawn(function () use ($connection, $number): void {
                $this->stream($connection, $number);
            });
        }
    }

    private function stream(Connection $connection, int $number): void
    {
        $buffer = '';

        try {
            while (($bytes = $connection->read()) !== '') {
                $buffer .= (string) $bytes;

                while (strlen($buffer) >= 2 && strlen($buffer) >= 2 + ($length = (ord($buffer[0]) << 8) | ord($buffer[1]))) {
                    $query = $this->query('tcp', $number, substr($buffer, 2, $length));
                    $buffer = substr($buffer, 2 + $length);
                    $answer = $query instanceof Query ? ($this->script)($query) : null;

                    if ($answer instanceof Closure) {
                        $answer($connection);

                        continue;
                    }

                    foreach ((array) $answer as $message) {
                        $connection->write(pack('n', strlen($message)) . $message);
                    }
                }
            }

            ++$this->ended;
        } catch (ConnectionLost) {
            ++$this->ended;
        } catch (SocketClosed) {
        } finally {
            $connection->close();
        }
    }

    private function query(string $transport, int $connection, string $bytes): ?Query
    {
        try {
            $message = Decoder::message($bytes);
        } catch (Malformed) {
            return null;
        }

        return $this->asked[] = new Query($transport, $connection, count($this->asked) + 1, $message->id, (string) $message->name, $message->type, $message->udpSize !== null, $bytes);
    }
}
