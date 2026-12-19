<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Internal;

use Closure;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * @internal
 */
final readonly class ClosureStep implements RequestHandlerInterface
{
    public function __construct(private Closure $middleware, private RequestHandlerInterface $next, private int $position) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = ($this->middleware)($request, $this->next);

        return $response instanceof ResponseInterface ? $response : throw Entries::returned($this->position, $response);
    }
}
