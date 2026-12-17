<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Tests\Integration;

use Interop\Http\Factory\RequestFactoryTestCase;
use Override;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Uri;

final class RequestFactoryTest extends RequestFactoryTestCase
{
    #[Override]
    protected function createRequestFactory(): HttpFactory
    {
        return new HttpFactory();
    }

    #[Override]
    protected function createUri($uri): Uri
    {
        return new Uri($uri);
    }
}
