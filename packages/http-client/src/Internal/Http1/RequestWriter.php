<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http1;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Client\Internal\Safety;

/**
 * @internal
 */
final class RequestWriter
{
    private const array BODILESS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'DELETE'];

    public static function head(RequestInterface $request, bool $decompress, ?string $target = null): string
    {
        $head = sprintf("%s %s HTTP/1.1\r\nHost: %s\r\n", $request->getMethod(), $target ?? self::target($request), self::host($request));

        foreach ($request->getHeaders() as $name => $values) {
            if (strcasecmp((string) $name, 'Host') === 0) {
                continue;
            }

            foreach ($values as $value) {
                $head .= $name . ': ' . $value . "\r\n";
            }
        }

        if (!$request->hasHeader('User-Agent')) {
            $head .= "User-Agent: psr-components/http-client\r\n";
        }

        if ($decompress && !$request->hasHeader('Accept-Encoding')) {
            $head .= "Accept-Encoding: gzip, deflate\r\n";
        }

        $userInfo = $request->getUri()->getUserInfo();

        if ($userInfo !== '' && !$request->hasHeader('Authorization')) {
            $head .= 'Authorization: Basic ' . base64_encode(rawurldecode($userInfo)) . "\r\n";
        }

        if (!$request->hasHeader('Content-Length') && !$request->hasHeader('Transfer-Encoding')) {
            $framing = self::framing($request);

            $head .= match ($framing->kind) {
                FramingKind::Length => 'Content-Length: ' . $framing->length . "\r\n",
                FramingKind::Chunked => "Transfer-Encoding: chunked\r\n",
                default => '',
            };
        }

        return $head . "\r\n";
    }

    public static function framing(RequestInterface $request): Framing
    {
        if ($request->hasHeader('Transfer-Encoding')) {
            return Framing::chunked();
        }

        if ($request->hasHeader('Content-Length')) {
            return Framing::length((int) $request->getHeaderLine('Content-Length'));
        }

        $size = self::size($request->getBody());

        if ($size === null) {
            return Safety::presumedEmpty($request) ? Framing::none() : Framing::chunked();
        }

        if ($size === 0 && in_array(strtoupper($request->getMethod()), self::BODILESS, true)) {
            return Framing::none();
        }

        return Framing::length($size);
    }

    public static function size(StreamInterface $body): ?int
    {
        $size = $body->getSize();

        return $size === null || $size < 0 || ($size === 0 && !$body->isSeekable()) ? null : $size;
    }

    public static function target(RequestInterface $request): string
    {
        $target = $request->getRequestTarget();
        $uri = $request->getUri();
        $path = $uri->getPath();
        $query = $uri->getQuery() === '' ? '' : '?' . $uri->getQuery();

        if ($target === '' || !str_starts_with($path, '/') || $target !== $path . $query) {
            return $target === '' ? '/' : $target;
        }

        $string = (string) $uri;
        $start = $uri->getScheme() === '' ? 0 : strlen($uri->getScheme()) + 1;

        if (substr($string, $start, 2) !== '//') {
            return $target;
        }

        $start += 2 + strcspn($string, '/?#', $start + 2);
        $raw = substr($string, $start, strcspn($string, '?#', $start));

        return str_starts_with($raw, '//') ? $raw . $query : $target;
    }

    public static function chunk(string $bytes): string
    {
        return $bytes === '' ? '' : dechex(strlen($bytes)) . "\r\n" . $bytes . "\r\n";
    }

    public static function lastChunk(): string
    {
        return "0\r\n\r\n";
    }

    public static function host(RequestInterface $request): string
    {
        if ($request->hasHeader('Host')) {
            return $request->getHeaderLine('Host');
        }

        $uri = $request->getUri();
        $host = $uri->getHost();

        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        $port = $uri->getPort();

        return $port === null ? $host : $host . ':' . $port;
    }
}
