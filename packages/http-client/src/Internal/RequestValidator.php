<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Internal\Http1\RequestWriter;

/**
 * @internal
 */
final class RequestValidator
{
    private const string ABSOLUTE = 'Use an absolute URI such as https://api.example.com/users';

    private const string TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';

    public static function check(RequestInterface $request): string
    {
        $method = $request->getMethod();

        if (preg_match(self::TOKEN, $method) !== 1) {
            throw new RequestError($request, sprintf('the method "%s" is not a valid token. Use a method such as GET or POST', $method));
        }

        $target = RequestWriter::target($request);

        if (preg_match('/^[\x21-\x7E]+$/D', $target) !== 1) {
            throw new RequestError($request, sprintf('the request target has a space or control character at byte %d. Percent-encode it', strspn($target, implode('', array_map(chr(...), range(0x21, 0x7E))))));
        }

        $uri = $request->getUri();
        $scheme = strtolower($uri->getScheme());

        if ($scheme === '') {
            throw new RequestError($request, 'the URI has no scheme. ' . self::ABSOLUTE);
        }

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new RequestError($request, sprintf('the scheme %s is not supported. Use http or https', $scheme));
        }

        $host = $uri->getHost();

        if ($host === '') {
            throw new RequestError($request, 'the URI has no host. ' . self::ABSOLUTE);
        }

        if (strpbrk($host, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x20\x7f/?#@\\") !== false) {
            throw new RequestError($request, sprintf('the host "%s" contains a character a host name cannot hold. Check the URI', $host));
        }

        foreach ($request->getHeaders() as $name => $values) {
            $name = (string) $name;

            if (preg_match(self::TOKEN, $name) !== 1) {
                throw new RequestError($request, sprintf("the header name \"%s\" is not a valid token. Use only letters, digits and !#$%%&'*+-.^_`|~", $name));
            }

            foreach ($values as $value) {
                if (strpbrk($value, "\r\n\0") !== false) {
                    throw new RequestError($request, sprintf('the value of the header %s contains a line break or NUL byte. Remove it; a header value is a single line', $name));
                }
            }
        }

        self::framing($request);

        return $target;
    }

    private static function framing(RequestInterface $request): void
    {
        $length = $request->hasHeader('Content-Length');
        $coding = $request->hasHeader('Transfer-Encoding');

        if ($length && $coding) {
            throw new RequestError($request, 'it sets both Content-Length and Transfer-Encoding. Remove both and the client frames the body itself');
        }

        if ($length && preg_match('/^\d{1,18}$/D', $request->getHeaderLine('Content-Length')) !== 1) {
            throw new RequestError($request, sprintf('the Content-Length "%s" is not a number of bytes. Remove it and the client sets it from the body', $request->getHeaderLine('Content-Length')));
        }

        $size = RequestWriter::size($request->getBody());

        if ($length && $size !== null && (int) $request->getHeaderLine('Content-Length') !== $size) {
            throw new RequestError($request, sprintf('the Content-Length "%s" does not match the body, which has %d bytes. Remove it and the client sets it from the body', $request->getHeaderLine('Content-Length'), $size));
        }

        if ($coding) {
            $codings = array_map(static fn(string $coding): string => strtolower(trim($coding)), explode(',', $request->getHeaderLine('Transfer-Encoding')));

            if (array_pop($codings) !== 'chunked' || in_array('chunked', $codings, true)) {
                throw new RequestError($request, sprintf('the Transfer-Encoding "%s" does not end with chunked. Remove it and the client frames the body itself', $request->getHeaderLine('Transfer-Encoding')));
            }
        }
    }

    public static function describe(RequestInterface $request): string
    {
        return addcslashes($request->getMethod() . ' ' . $request->getUri()->withUserInfo('')->withQuery('')->withFragment('')->__toString(), "\0..\37\177");
    }
}
