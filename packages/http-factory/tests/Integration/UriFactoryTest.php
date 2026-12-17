<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Tests\Integration;

use Interop\Http\Factory\UriFactoryTestCase;
use Override;
use PsrComponents\Http\Factory\HttpFactory;

final class UriFactoryTest extends UriFactoryTestCase
{
    #[Override]
    protected function createUriFactory(): HttpFactory
    {
        return new HttpFactory();
    }
}
