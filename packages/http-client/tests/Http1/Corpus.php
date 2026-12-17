<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Http1;

use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
use PsrComponents\Http\Client\Internal\Http1\Framing;
use PsrComponents\Http\Client\Internal\Http1\FramingKind;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Http1\ResponseParser;

final class Corpus
{
    /** @return array<string, string> */
    public static function accepted(): array
    {
        return [
            'length' => "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: 5\r\n\r\nhello",
            'chunked' => "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n6;ext=1\r\n world\r\n0\r\nX-Trailer: t\r\n\r\n",
            'until close' => "HTTP/1.0 200 OK\r\nServer: old\r\n\r\nall of it",
            'no reason' => "HTTP/1.1 204\r\n\r\n",
            'empty reason' => "HTTP/1.1 404 \r\nContent-Length: 0\r\n\r\n",
            'repeated length' => "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nContent-Length: 2\r\n\r\nok",
            'listed length' => "HTTP/1.1 200 OK\r\nContent-Length: 2, 2\r\n\r\nok",
            'cookies' => "HTTP/1.1 200 OK\r\nSet-Cookie: a=1\r\nset-cookie: b=2\r\nContent-Length: 0\r\n\r\n",
            'obs-text' => "HTTP/1.1 200 OK\r\nX-Name: caf\xe9\r\nContent-Length: 0\r\n\r\n",
            'uppercase hex' => "HTTP/1.1 200 OK\r\nTransfer-Encoding: Chunked\r\n\r\nA\r\n0123456789\r\n0\r\n\r\n",
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function rejected(): array
    {
        return [
            'oversized head' => ["HTTP/1.1 200 OK\r\nX-Big: " . str_repeat('a', 65_536) . "\r\n\r\n", 'the response head is larger than 65536 bytes'],
            'too many fields' => ["HTTP/1.1 200 OK\r\n" . str_repeat("X-A: 1\r\n", 201) . "\r\n", 'the response has more than 200 header fields'],
            'HTTP/2 status line' => ["HTTP/2 200 OK\r\n\r\n", 'the status line "HTTP/2 200 OK" is not HTTP/1.x'],
            'two-digit status' => ["HTTP/1.1 20 OK\r\n\r\n", 'the status line "HTTP/1.1 20 OK" is not HTTP/1.x'],
            'ICY' => ["ICY 200 OK\r\n\r\n", 'the status line "ICY 200 OK" is not HTTP/1.x'],
            'status out of range' => ["HTTP/1.1 600 Odd\r\n\r\n", 'the status code 600 is outside 100 to 599'],
            'space in a name' => ["HTTP/1.1 200 OK\r\nX Bad: 1\r\n\r\n", 'the header line "X Bad: 1" is not a valid field'],
            'space before the colon' => ["HTTP/1.1 200 OK\r\nX-Bad : 1\r\n\r\n", 'the header line "X-Bad : 1" is not a valid field'],
            'no colon' => ["HTTP/1.1 200 OK\r\nnonsense\r\n\r\n", 'the header line "nonsense" is not a valid field'],
            'obs-fold' => ["HTTP/1.1 200 OK\r\nX-A: 1\r\n 2\r\n\r\n", 'the response folds a header over two lines, which HTTP/1.1 forbids'],
            'control character' => ["HTTP/1.1 200 OK\r\nX-A: 1\x002\r\n\r\n", 'the header X-A contains a control character'],
            'bare CR' => ["HTTP/1.1 200 OK\r\nX-A: 1\r2\r\n\r\n", 'a line in the response head contains a bare CR or LF'],
            'bare LF' => ["HTTP/1.1 200 OK\nContent-Length: 0\n\n", 'a line in the response head contains a bare CR or LF'],
            'length and chunked' => ["HTTP/1.1 200 OK\r\nContent-Length: 5\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n", 'the response sets both Transfer-Encoding and Content-Length'],
            'differing lengths' => ["HTTP/1.1 200 OK\r\nContent-Length: 5\r\nContent-Length: 6\r\n\r\nhello", 'the response has conflicting Content-Length values'],
            'differing listed lengths' => ["HTTP/1.1 200 OK\r\nContent-Length: 5, 6\r\n\r\nhello", 'the response has conflicting Content-Length values'],
            'negative length' => ["HTTP/1.1 200 OK\r\nContent-Length: -1\r\n\r\n", 'the Content-Length "-1" is not a number of bytes'],
            'word length' => ["HTTP/1.1 200 OK\r\nContent-Length: abc\r\n\r\n", 'the Content-Length "abc" is not a number of bytes'],
            'exponent length' => ["HTTP/1.1 200 OK\r\nContent-Length: 1e3\r\n\r\n", 'the Content-Length "1e3" is not a number of bytes'],
            'huge length' => ["HTTP/1.1 200 OK\r\nContent-Length: 99999999999999999999\r\n\r\n", 'the Content-Length "99999999999999999999" is not a number of bytes'],
            'gzip transfer coding' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: gzip\r\n\r\n", 'the transfer coding "gzip" is not supported; only chunked is'],
            'chunked not final' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked, gzip\r\n\r\n", 'the transfer coding "chunked, gzip" is not supported; only chunked is'],
            'long chunk-size line' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5;" . str_repeat('x', 1_024) . "\r\nhello\r\n0\r\n\r\n", 'a chunk-size line is longer than 1024 bytes'],
            'non-hex chunk size' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\nhello\r\n0\r\n\r\n", 'the chunk size "zz" is not hexadecimal'],
            'huge chunk size' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nfffffffffffffffff\r\n", 'the chunk size "fffffffffffffffff" is not hexadecimal'],
            'chunk without CRLF' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhelloXX0\r\n\r\n", 'a chunk is not followed by CRLF'],
            'bare LF in chunk size' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\nhello\r\n0\r\n\r\n", 'a chunk-size line ends with a bare LF'],
        ];
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string} */
    public static function parse(string $bytes, string $method = 'GET'): array
    {
        $buffer = $bytes;
        $head = ResponseParser::head($buffer);

        if ($head === null) {
            throw new Malformed('the response head is incomplete');
        }

        $framing = Framing::forResponse($head, $method);
        $body = match ($framing->kind) {
            FramingKind::None => '',
            FramingKind::Length => substr($buffer, 0, $framing->length),
            FramingKind::UntilClose => $buffer,
            FramingKind::Chunked => self::chunked($buffer),
        };

        return ['status' => $head->status, 'headers' => $head->headers, 'body' => $body];
    }

    private static function chunked(string $buffer): string
    {
        $decoder = new ChunkedDecoder();

        return $decoder->feed($buffer);
    }
}
