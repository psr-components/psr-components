<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Internal;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Exceptions\RequestNotHandled;

/**
 * @internal
 */
final class Unhandled implements RequestHandlerInterface
{
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw new RequestNotHandled($request);
    }
}
