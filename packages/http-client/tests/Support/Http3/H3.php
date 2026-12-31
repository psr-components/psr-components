<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

use Closure;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Http3\FrameReader;
use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\FrameType;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use RuntimeException;

final class H3
{
    /** @param list<array{string, string}> $fields */
    public static function headers(array $fields): string
    {
        return Frames::encode(FrameType::HEADERS, new Encoder()->encode($fields));
    }

    public static function data(string $bytes): string
    {
        return Frames::encode(FrameType::DATA, $bytes);
    }

    /** @return list<array{string, string}> */
    public static function get(H3Server $server, string $path = '/'): array
    {
        return [[':method', 'GET'], [':scheme', 'https'], [':authority', '127.0.0.1:' . $server->port()], [':path', $path]];
    }

    /** @param (Closure(string, int): Datagrams)|null $datagrams */
    public static function connect(H3Server $server, ?Closure $datagrams = null): QuicConnection
    {
        $quic = $datagrams === null
            ? Engine::connect(Engine::loaded(), '127.0.0.1', '127.0.0.1', $server->port(), $server->tls(), ['h3'], ErrorCode::describe(...))
            : PhpQuicConnection::connect('127.0.0.1', '127.0.0.1', $server->port(), $server->tls(), ['h3'], $datagrams, ErrorCode::describe(...));
        Driver::until($quic, $quic->established(...), Deadline::in(5));

        return $quic;
    }

    /** @param list<array{string, string}> $fields */
    public static function send(QuicConnection $quic, array $fields, string $body = '', bool $fin = true): int
    {
        $id = $quic->openBidirectional() ?? throw new RuntimeException('The test server granted no bidirectional stream.');
        $bytes = self::headers($fields) . ($body === '' ? '' : self::data($body));
        $written = $quic->write($id, $bytes, $fin);

        if ($written !== \strlen($bytes)) {
            throw new RuntimeException('The request did not fit the stream credit the test server granted.');
        }

        return $id;
    }

    public static function receive(QuicConnection $quic, int $id): string
    {
        $bytes = '';
        Driver::until($quic, static function () use ($quic, $id, &$bytes): bool {
            $bytes .= $quic->read($id);

            return $quic->finished($id);
        }, Deadline::in(5));

        return $bytes;
    }

    /** @return array{list<array{string, string}>, string} */
    public static function decode(string $bytes): array
    {
        $reader = new FrameReader(1 << 24);
        $reader->push($bytes);
        $fields = null;
        $body = '';

        while (($frame = $reader->next()) !== null) {
            if ($frame->type === FrameType::HEADERS) {
                $fields ??= new Decoder()->decode($frame->payload);
            } elseif ($frame->type === FrameType::DATA) {
                $body .= $frame->payload;
            }
        }

        return [$fields ?? [], $body];
    }
}
