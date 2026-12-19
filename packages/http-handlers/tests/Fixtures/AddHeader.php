<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class AddHeader implements MiddlewareInterface
{
    public function __construct(private string $value) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $seen = $request->getAttribute('seen', []);
        $seen = \is_array($seen) ? $seen : [];

        return $handler->handle($request->withAttribute('seen', [...$seen, $this->value]))->withAddedHeader('X-Added', $this->value);
    }
}
