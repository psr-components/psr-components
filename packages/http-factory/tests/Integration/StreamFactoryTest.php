<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Tests\Integration;

use Interop\Http\Factory\StreamFactoryTestCase;
use Override;
use PsrComponents\Http\Factory\HttpFactory;

final class StreamFactoryTest extends StreamFactoryTestCase
{
    #[Override]
    protected function createStreamFactory(): HttpFactory
    {
        return new HttpFactory();
    }
}
