<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Tests\Integration;

use Interop\Http\Factory\UploadedFileFactoryTestCase;
use Override;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Stream;

final class UploadedFileFactoryTest extends UploadedFileFactoryTestCase
{
    #[Override]
    protected function createUploadedFileFactory(): HttpFactory
    {
        return new HttpFactory();
    }

    #[Override]
    protected function createStream($content): Stream
    {
        return new Stream($content);
    }
}
