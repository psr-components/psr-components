<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CallsNextTwice implements MiddlewareInterface
{
    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $handler->handle($request);

        return $handler->handle($request->withAttribute('attempt', 2));
    }
}
