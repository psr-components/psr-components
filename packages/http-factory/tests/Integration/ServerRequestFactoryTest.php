<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Tests\Integration;

use Interop\Http\Factory\ServerRequestFactoryTestCase;
use Override;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Uri;

#[BackupGlobals(true)]
final class ServerRequestFactoryTest extends ServerRequestFactoryTestCase
{
    #[Override]
    protected function createServerRequestFactory(): HttpFactory
    {
        return new HttpFactory();
    }

    #[Override]
    protected function createUri($uri): Uri
    {
        return new Uri($uri);
    }
}
