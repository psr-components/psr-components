<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

use Closure;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Listener;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Scope;

final class MdnsPeer
{
    /** @var list<array{op: int, flags: int, ifindex: int, protocol: ?int, name: string, type: ?int}> */
    public array $requests = [];

    /** @var list<string> */
    public array $received = [];

    public int $ended = 0;

    /** @param Closure(array{op: int, flags: int, ifindex: int, protocol: ?int, name: string, type: ?int}): (list<string>|Closure(Connection): void|null) $script */
    private function __construct(public readonly string $path, private readonly Closure $script) {}

    /**
     * @template T
     * @param Closure(array{op: int, flags: int, ifindex: int, protocol: ?int, name: string, type: ?int}): (list<string>|Closure(Connection): void|null) $script
     * @param Closure(self): T $body
     * @return T
     */
    public static function serve(Closure $script, Closure $body): mixed
    {
        return Scope::open(static function (Scope $scope) use ($script, $body): mixed {
            $peer = new self(Machine::path('mdns.sock'), $script);
            $listener = Unix::listen($peer->path);
            $scope->spawn(static function () use ($peer, $scope, $listener): void {
                $peer->accept($scope, $listener);
            });

            try {
                return $body($peer);
            } finally {
                $scope->cancel();
                $listener->close();
            }
        }, timeout: 10);
    }

    public static function code(int $error): string
    {
        return pack('N', $error & 0xFFFF_FFFF);
    }

    public static function reply(int $operation, int $flags, int $ifindex, int $error, string $name, int $type, string $rdata, int $ttl): string
    {
        $body = pack('NNN', $flags, $ifindex & 0xFFFF_FFFF, $error & 0xFFFF_FFFF) . $name . "\0" . pack('nnn', $type, 1, strlen($rdata)) . $rdata . pack('N', $ttl);

        return pack('NNNN', 1, strlen($body), 0, $operation) . str_repeat("\0", 8) . pack('N', 0) . $body;
    }

    private function accept(Scope $scope, Listener $listener): void
    {
        while (($connection = $listener->accept()) instanceof Connection) {
            $scope->spawn(function () use ($connection): void {
                $this->converse($connection);
            });
        }
    }

    private function converse(Connection $connection): void
    {
        $buffer = '';

        try {
            while (strlen($buffer) < 28 || strlen($buffer) < 28 + (int) unpack('N', $buffer, 4)[1]) {
                $bytes = $connection->read();

                if ($bytes === '') {
                    ++$this->ended;
                }

                if ($bytes === null || $bytes === '') {
                    return;
                }

                $buffer .= $bytes;
            }

            $this->received[] = $buffer;
            $request = self::request($buffer);
            $this->requests[] = $request;
            $answer = ($this->script)($request);

            if ($answer instanceof Closure) {
                $answer($connection);
            } else {
                foreach ($answer ?? [] as $bytes) {
                    $connection->write($bytes);
                }
            }

            while (($bytes = $connection->read()) !== null && $bytes !== '') {
            }

            if ($bytes === '') {
                ++$this->ended;
            }
        } catch (ConnectionLost) {
            ++$this->ended;
        } catch (SocketClosed) {
        } finally {
            $connection->close();
        }
    }

    /** @return array{op: int, flags: int, ifindex: int, protocol: ?int, name: string, type: ?int} */
    private static function request(string $bytes): array
    {
        $operation = (int) unpack('N', $bytes, 12)[1];
        $body = substr($bytes, 28);
        $start = $operation === 15 ? 12 : 8;
        $end = (int) strpos($body, "\0", $start);

        return [
            'op' => $operation,
            'flags' => (int) unpack('N', $body)[1],
            'ifindex' => (int) unpack('N', $body, 4)[1],
            'protocol' => $operation === 15 ? (int) unpack('N', $body, 8)[1] : null,
            'name' => substr($body, $start, $end - $start),
            'type' => $operation === 15 ? null : (int) unpack('n', $body, $end + 1)[1],
        ];
    }
}
