<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Http\Psr7Test\UriIntegrationTest;
use Override;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Uri;

final class UriTest extends UriIntegrationTest
{
    use IgnoresDiscardedResults;

    #[Override]
    public function createUri($uri): UriInterface
    {
        return new Uri($uri);
    }
}
