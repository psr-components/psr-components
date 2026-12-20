<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Http\Psr7Test\ServerRequestIntegrationTest;
use Override;
use Psr\Http\Message\ServerRequestInterface;
use PsrComponents\Http\Message\ServerRequest;

final class ServerRequestTest extends ServerRequestIntegrationTest
{
    use IgnoresDiscardedResults;

    #[Override]
    public function createSubject(): ServerRequestInterface
    {
        return new ServerRequest('GET', '/', serverParams: $_SERVER);
    }
}
