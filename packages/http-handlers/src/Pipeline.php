<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers;

use Closure;
use NoDiscard;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Internal\ClosureHandler;
use PsrComponents\Http\Handlers\Internal\ClosureStep;
use PsrComponents\Http\Handlers\Internal\Entries;
use PsrComponents\Http\Handlers\Internal\Step;
use PsrComponents\Http\Handlers\Internal\Unhandled;

final readonly class Pipeline implements RequestHandlerInterface, MiddlewareInterface
{
    /** @var list<MiddlewareInterface|Closure> */
    private array $entries;

    private RequestHandlerInterface $chain;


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
        $this->chain = self::chain($this->entries, $terminal);
    }

    #[NoDiscard]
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
        return self::chain($this->entries, $handler)->handle($request);
    }

    /**
     * @param list<MiddlewareInterface|Closure> $entries
     */
    private static function chain(array $entries, RequestHandlerInterface $next): RequestHandlerInterface
    {
        for ($position = \count($entries) - 1; $position >= 0; $position--) {
            $entry = $entries[$position];
            $next = match (true) {
                $entry instanceof self => self::chain($entry->entries, $next),
                $entry instanceof Closure => new ClosureStep($entry, $next, $position),
                default => new Step($entry, $next),
            };
        }

        return $next;
    }
}
