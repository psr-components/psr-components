<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Http\Psr7Test\RequestIntegrationTest;
use Override;
use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Message\Request;

final class RequestTest extends RequestIntegrationTest
{
    use IgnoresDiscardedResults;

    #[Override]
    public function createSubject(): RequestInterface
    {
        return new Request('GET', '/');
    }
}
