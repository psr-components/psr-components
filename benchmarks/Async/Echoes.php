<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Amp\Socket\Socket;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Scope;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use RuntimeException;

use function Amp\async;

final class Echoes
{
    private const int ROUND_TRIPS = 1_000;

    private const int MESSAGE = 1_024;

    public static function psrComponents(Connection $client, Connection $server): int
    {
        return Scope::open(static function (Scope $scope) use ($client, $server): int {
            $scope->spawn(static function () use ($server): void {
                $left = self::ROUND_TRIPS * self::MESSAGE;

                while ($left > 0) {
                    $chunk = (string) $server->read();

                    if ($chunk === '') {
                        throw new RuntimeException('The client closed the connection.');
                    }

                    $server->write($chunk);
                    $left -= \strlen($chunk);
                }
            });
            $message = str_repeat('x', self::MESSAGE);
            $received = 0;

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                $client->write($message);
                $echoed = 0;

                while ($echoed < self::MESSAGE) {
                    $chunk = (string) $client->read();

                    if ($chunk === '') {
                        throw new RuntimeException('The server closed the connection.');
                    }

                    $echoed += \strlen($chunk);
                }

                $received += $echoed;
            }

            return $received;
        });
    }

    public static function amphp(Socket $client, Socket $server): int
    {
        $echo = async(static function () use ($server): void {
            $left = self::ROUND_TRIPS * self::MESSAGE;

            while ($left > 0) {
                $chunk = $server->read() ?? throw new RuntimeException('The client closed the connection.');
                $server->write($chunk);
                $left -= \strlen($chunk);
            }
        });
        $message = str_repeat('x', self::MESSAGE);
        $received = 0;

        for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
            $client->write($message);
            $echoed = 0;

            while ($echoed < self::MESSAGE) {
                $echoed += \strlen($client->read() ?? throw new RuntimeException('The server closed the connection.'));
            }

            $received += $echoed;
        }

        $echo->await();

        return $received;
    }

    public static function react(ConnectionInterface $client, ConnectionInterface $server): int
    {
        $message = str_repeat('x', self::MESSAGE);
        $received = 0;
        $echo = static function (string $data) use ($server): void {
            $server->write($data);
        };
        $count = static function (string $data) use ($client, $message, &$received): void {
            $received += \strlen($data);

            if ($received % self::MESSAGE !== 0) {
                return;
            }

            if ($received < self::ROUND_TRIPS * self::MESSAGE) {
                $client->write($message);
            } else {
                Loop::stop();
            }
        };
        $server->on('data', $echo);
        $client->on('data', $count);
        $client->write($message);
        Loop::run();
        $server->removeListener('data', $echo);
        $client->removeListener('data', $count);

        return $received;
    }
}
