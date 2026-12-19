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
final readonly class ClosureHandler implements RequestHandlerInterface
{
    public function __construct(private Closure $handler, private int $position) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = ($this->handler)($request);

        return $response instanceof ResponseInterface ? $response : throw Entries::returned($this->position, $response);
    }
}
