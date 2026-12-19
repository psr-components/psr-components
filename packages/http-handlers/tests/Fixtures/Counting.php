<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Message\Response;

final class Counting implements RequestHandlerInterface
{
    public int $count = 0;

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->count++;

        return new Response(200, ['X-Count' => (string) $this->count, 'X-Attempt' => (string) json_encode($request->getAttribute('attempt'))]);
    }
}
