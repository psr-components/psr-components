<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Exceptions\RequestError;

final class RequestValidator
{
    private const string ABSOLUTE = 'Use an absolute URI such as https://api.example.com/users';

    public static function check(RequestInterface $request): void
    {
        $uri = $request->getUri();
        $scheme = strtolower($uri->getScheme());

        if ($scheme === '') {
            throw new RequestError($request, 'the URI has no scheme. ' . self::ABSOLUTE);
        }

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new RequestError($request, sprintf('the scheme %s is not supported. Use http or https', $scheme));
        }

        if ($uri->getHost() === '') {
            throw new RequestError($request, 'the URI has no host. ' . self::ABSOLUTE);
        }

        foreach ($request->getHeaders() as $name => $values) {
            $name = (string) $name;

            if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D', $name) !== 1) {
                throw new RequestError($request, sprintf("the header name \"%s\" is not a valid token. Use only letters, digits and !#$%%&'*+-.^_`|~", $name));
            }

            foreach ($values as $value) {
                if (strpbrk($value, "\r\n\0") !== false) {
                    throw new RequestError($request, sprintf('the value of the header %s contains a line break or NUL byte. Remove it; a header value is a single line', $name));
                }
            }
        }
    }

    public static function describe(RequestInterface $request): string
    {
        return addcslashes($request->getMethod() . ' ' . $request->getUri()->withUserInfo('')->withQuery('')->withFragment('')->__toString(), "\0..\37\177");
    }
}
