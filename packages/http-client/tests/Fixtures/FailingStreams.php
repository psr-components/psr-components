<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use Closure;
use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Factory\HttpFactory;

final readonly class FailingStreams implements StreamFactoryInterface
{
    /** @param Closure(string, string): StreamInterface $fromFile */
    public function __construct(private Closure $fromFile) {}

    #[Override]
    public function createStream(string $content = ''): StreamInterface
    {
        return new HttpFactory()->createStream($content);
    }

    #[Override]
    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        return ($this->fromFile)($filename, $mode);
    }

    #[Override]
    public function createStreamFromResource($resource): StreamInterface
    {
        return new HttpFactory()->createStreamFromResource($resource);
    }
}
