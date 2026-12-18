<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;

final class H2
{
    public const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    /** @param array<int, int> $values */
    public static function settings(array $values = []): string
    {
        return self::encode(Frames::settings($values));
    }

    public static function settingsAck(): string
    {
        return self::encode(Frames::settings([], true));
    }

    /** @param array<string, string>|list<array{string, string}> $fields */
    public static function headers(int $stream, array $fields, bool $end = false, int $maxFrameSize = 16_384): string
    {
        $pairs = array_is_list($fields) ? $fields : array_map(null, array_keys($fields), array_values($fields));

        return implode('', array_map(self::encode(...), Frames::headers($stream, new Hpack()->encode($pairs), $end, $maxFrameSize)));
    }

    public static function data(int $stream, string $bytes, bool $end = true): string
    {
        $pieces = $bytes === '' ? [''] : str_split($bytes, 16_384);
        $last = count($pieces) - 1;

        return implode('', array_map(static fn(int $index): string => self::encode(Frames::data($stream, $pieces[$index], $end && $index === $last)), array_keys($pieces)));
    }

    /** @param array<string, string>|list<array{string, string}> $headers */
    public static function response(int $stream, int $status, array $headers = [], string $body = ''): string
    {
        $pairs = array_is_list($headers) ? $headers : array_map(null, array_keys($headers), array_values($headers));

        return self::headers($stream, [[':status', (string) $status], ...$pairs], $body === '') . ($body === '' ? '' : self::data($stream, $body));
    }

    public static function goaway(int $lastStream, ErrorCode $code = ErrorCode::NoError, string $debug = ''): string
    {
        return self::encode(Frames::goaway($lastStream, $code, $debug));
    }

    public static function rst(int $stream, ErrorCode $code): string
    {
        return self::encode(Frames::rst($stream, $code));
    }

    public static function ping(string $opaque, bool $ack = false): string
    {
        return self::encode(Frames::ping($opaque, $ack));
    }

    public static function windowUpdate(int $stream, int $increment): string
    {
        return self::encode(Frames::windowUpdate($stream, $increment));
    }

    public static function encode(Frame $frame): string
    {
        return new Frames()->encode($frame);
    }
}
