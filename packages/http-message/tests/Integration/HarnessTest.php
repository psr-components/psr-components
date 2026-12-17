<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Http\Psr7Test\BaseTest;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\UploadedFile;
use PsrComponents\Http\Message\Uri;

final class HarnessTest extends BaseTest
{
    public function testBuildsOurUri(): void
    {
        self::assertInstanceOf(Uri::class, $this->buildUri('/'));
    }

    public function testBuildsOurStream(): void
    {
        self::assertInstanceOf(Stream::class, $this->buildStream('x'));
    }

    public function testBuildsOurUploadedFile(): void
    {
        self::assertInstanceOf(UploadedFile::class, $this->buildUploadableFile('x'));
    }
}
