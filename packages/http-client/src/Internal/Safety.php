<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\RequestInterface;

/**
 * @internal
 */
final class Safety
{
    private const array SAFE = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'];

    private const array WITHOUT_BODY = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    public static function repeatable(RequestInterface $request): bool
    {
        return in_array(strtoupper($request->getMethod()), self::SAFE, true) || $request->hasHeader('Idempotency-Key');
    }

    public static function resendable(RequestInterface $request): bool
    {
        return $request->getBody()->isSeekable() || self::presumedEmpty($request);
    }

    public static function presumedEmpty(RequestInterface $request): bool
    {
        $body = $request->getBody();

        return !$body->isSeekable()
            && $body->getSize() === 0
            && !$request->hasHeader('Content-Length')
            && !$request->hasHeader('Transfer-Encoding')
            && in_array(strtoupper($request->getMethod()), self::WITHOUT_BODY, true);
    }
}
