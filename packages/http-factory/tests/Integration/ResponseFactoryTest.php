<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Tests\Integration;

use Interop\Http\Factory\ResponseFactoryTestCase;
use Override;
use PsrComponents\Http\Factory\HttpFactory;

final class ResponseFactoryTest extends ResponseFactoryTestCase
{
    #[Override]
    protected function createResponseFactory(): HttpFactory
    {
        return new HttpFactory();
    }
}
