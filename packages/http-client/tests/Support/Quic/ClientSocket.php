<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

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
        return match (true) {
            $from instanceof UdpDatagrams => self::property($from, 'socket'),
            $from instanceof PhpQuicConnection => self::of(self::property($from, 'datagrams')),
            $from instanceof ExtQuicConnection => self::extension(self::property($from, 'connection')),
            default => self::of(self::property($from, 'inner')),
        };
    }

    public static function close(QuicConnection $connection): void
    {
        fclose(self::of($connection));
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
