<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Http\Psr7Test\StreamIntegrationTest;
use Override;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Message\Stream;

final class StreamTest extends StreamIntegrationTest
{
    use IgnoresDiscardedResults;

    private const string OFFLINE = 'Needs the network; tests/StreamTest.php pins the same behaviour with a local pipe.';

    protected $skippedTests = [
        'testIsNotSeekable' => self::OFFLINE,
        'testIsNotWritable' => self::OFFLINE,
        'testIsNotReadable' => self::OFFLINE,
        'testRewindNotSeekable' => self::OFFLINE,
    ];

    #[Override]
    public function createStream($data): StreamInterface
    {
        return $data instanceof StreamInterface ? $data : new Stream($data);
    }
}
