<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Http\Client\Internal\Quic\Ext\ExtQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Ext\Quic\Connection;
use ReflectionProperty;
use RuntimeException;

final class ClientSocket
{
    /** @return resource|closed-resource */
    public static function of(QuicConnection|Datagrams $from): mixed
    {
        $transport = self::transport($from);

        return $transport instanceof Udp ? Sockets::stream($transport) : self::extension(self::property($transport, 'connection'));
    }

    public static function udp(QuicConnection|Datagrams $from): Udp
    {
        $transport = self::transport($from);

        return $transport instanceof Udp ? $transport : throw new RuntimeException('The extension holds this connection\'s socket, not Net\\Udp.');
    }

    public static function close(QuicConnection $connection): void
    {
        $transport = self::transport($connection);

        if ($transport instanceof Udp) {
            $transport->close();
        } else {
            fclose(self::of($connection));
        }
    }

    private static function transport(mixed $from): Udp|ExtQuicConnection
    {
        return match (true) {
            $from instanceof UdpDatagrams => self::held(self::property($from, 'udp')),
            $from instanceof PhpQuicConnection => self::transport(self::property($from, 'datagrams')),
            $from instanceof ExtQuicConnection => $from,
            \is_object($from) => self::transport(self::property($from, 'inner')),
            default => throw new RuntimeException('Nothing here holds the client\'s UDP socket.'),
        };
    }

    private static function held(mixed $udp): Udp
    {
        return $udp instanceof Udp ? $udp : throw new RuntimeException('UdpDatagrams holds no Net\\Udp.');
    }

    private static function property(object $of, string $name): mixed
    {
        return new ReflectionProperty($of, $name)->getValue($of);
    }

    /** @return resource|closed-resource */
    private static function extension(mixed $connection): mixed
    {
        return $connection instanceof Connection ? $connection->socket() : throw new RuntimeException('ExtQuicConnection holds no extension connection.');
    }
}
