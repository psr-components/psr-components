<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers;

use Closure;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Internal\ClosureHandler;
use PsrComponents\Http\Handlers\Internal\Entries;
use PsrComponents\Http\Handlers\Internal\Unhandled;

final readonly class Pipeline implements RequestHandlerInterface
{
    /** @var list<MiddlewareInterface|Closure> */
    private array $entries;

    private RequestHandlerInterface $chain;

    /**
     * @param list<MiddlewareInterface|Closure> $middleware
     */
    public function __construct(array $middleware = [], RequestHandlerInterface|Closure|null $fallback = null)
    {
        $this->entries = Entries::normalise($middleware);
        $terminal = match (true) {
            $fallback instanceof Closure => new ClosureHandler($fallback, \count($this->entries)),
            $fallback instanceof RequestHandlerInterface => $fallback,
            default => new Unhandled(),
        };
        $this->chain = Entries::chain($this->entries, $terminal);
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->chain->handle($request);
    }
}
