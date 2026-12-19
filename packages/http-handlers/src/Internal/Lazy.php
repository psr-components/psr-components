<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Internal;

use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Exceptions\InvalidMiddleware;

/**
 * @internal
 */
final readonly class Lazy implements MiddlewareInterface
{
    public function __construct(private ContainerInterface $container, private string $id, private int $position) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $middleware = $this->container->get($this->id);

        if (!$middleware instanceof MiddlewareInterface) {
            throw new InvalidMiddleware($this->position, $this->id, \sprintf('resolved to %s, not a MiddlewareInterface. Bind the ID to a middleware in the container.', get_debug_type($middleware)));
        }

        return $middleware->process($request, $handler);
    }
}
