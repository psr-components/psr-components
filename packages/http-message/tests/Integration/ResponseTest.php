<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Http\Psr7Test\ResponseIntegrationTest;
use Override;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Message\Response;

final class ResponseTest extends ResponseIntegrationTest
{
    use IgnoresDiscardedResults;

    #[Override]
    public function createSubject(): ResponseInterface
    {
        return new Response();
    }
}
