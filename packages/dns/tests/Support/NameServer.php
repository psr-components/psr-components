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
    private function __construct(public readonly int $port, private readonly Closure $script)
    {
        $this->server = '127.0.0.1:' . $port;
    }

    /**
     * @template T
     * @param Closure(Query): (string|list<string>|Closure|null) $script
     * @param Closure(self): T $body
     * @return T
     */
    public static function serve(Closure $script, Closure $body): mixed
    {
        return Scope::open(static function (Scope $scope) use ($script, $body): mixed {
            [$listener, $udp] = self::bind();
            $server = new self((int) $listener->port, $script);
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

    /** @return array{Listener, Udp} */
    private static function bind(): array
    {
        for ($tries = 1; ; ++$tries) {
            $listener = Tcp::listen('127.0.0.1', 0);

            try {
                return [$listener, Udp::bind('127.0.0.1', (int) $listener->port)];
            } catch (ListenFailed $failed) {
                $listener->close();

                if ($tries === 10) {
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
