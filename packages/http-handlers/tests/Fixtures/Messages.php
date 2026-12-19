<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;

final class Messages
{
    public static function request(string $method = 'GET', string $uri = '/orders/7'): ServerRequestInterface
    {
        return new ServerRequest($method, $uri);
    }

    public static function echo(): Closure
    {
        return static function (ServerRequestInterface $request): ResponseInterface {
            $seen = $request->getAttribute('seen', []);

            return new Response(200, [
                'X-Seen' => implode(',', \is_array($seen) ? array_map(strval(...), $seen) : []),
                'X-Id' => $request->getHeaderLine('X-Id'),
            ]);
        };
    }
}
