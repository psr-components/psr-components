<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Http\Psr7Test\UploadedFileIntegrationTest;
use Override;
use Psr\Http\Message\UploadedFileInterface;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\UploadedFile;

final class UploadedFileTest extends UploadedFileIntegrationTest
{
    use IgnoresDiscardedResults;

    #[Override]
    public function createSubject(): UploadedFileInterface
    {
        return new UploadedFile(new Stream('writing to tempfile'), 19);
    }
}
