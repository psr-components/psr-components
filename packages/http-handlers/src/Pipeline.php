<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers;

use Closure;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Internal\ClosureHandler;
use PsrComponents\Http\Handlers\Internal\Entries;
use PsrComponents\Http\Handlers\Internal\Slot;
use PsrComponents\Http\Handlers\Internal\Unhandled;

final readonly class Pipeline implements RequestHandlerInterface, MiddlewareInterface
{
    /** @var list<MiddlewareInterface|Closure> */
    private array $entries;

    private RequestHandlerInterface $chain;

    private Slot $nested;

    /**
     * @param list<MiddlewareInterface|Closure|string> $middleware
     */
    public function __construct(
        array $middleware = [],
        private RequestHandlerInterface|Closure|null $fallback = null,
        private ?ContainerInterface $container = null,
    ) {
        $this->entries = Entries::normalise($middleware, $container);
        $terminal = match (true) {
            $fallback instanceof Closure => new ClosureHandler($fallback, \count($this->entries)),
            $fallback instanceof RequestHandlerInterface => $fallback,
            default => new Unhandled(),
        };
        $this->chain = Entries::chain($this->entries, $terminal);
        $this->nested = new Slot();
    }

    public function pipe(MiddlewareInterface|Closure|string ...$middleware): self
    {
        return new self([...$this->entries, ...array_values($middleware)], $this->fallback, $this->container);
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->chain->handle($request);
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $cached = $this->nested->chain;

        if ($cached === null || $cached[0] !== $handler) {
            $cached = [$handler, Entries::chain($this->entries, $handler)];
            $this->nested->chain = $cached;
        }

        return $cached[1]->handle($request);
    }
}
