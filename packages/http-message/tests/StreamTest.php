<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Exceptions\InvalidStream;
use PsrComponents\Http\Message\Exceptions\StreamFailed;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\Tests\Fixtures\FailingWrapper;
use PsrComponents\Http\Message\Tests\Fixtures\SizedWrapper;

function detachedStream(): Stream
{
    $stream = new Stream('abc');
    $stream->detach();

    return $stream;
}

it('serves a string body without opening a resource', function (): void {
    $stream = new Stream('hello world');

    expect($stream->read(5))->toBe('hello')
        ->and($stream->tell())->toBe(5)
        ->and($stream->eof())->toBeFalse()
        ->and($stream->getContents())->toBe(' world')
        ->and($stream->eof())->toBeTrue()
        ->and($stream->getSize())->toBe(11)
        ->and($stream->isReadable() && $stream->isWritable() && $stream->isSeekable())->toBeTrue()
        ->and((string) $stream)->toBe('hello world');
});

it('seeks within a string body', function (): void {
    $stream = new Stream('abcdef');
    $stream->seek(2);
    $stream->seek(1, SEEK_CUR);
    expect($stream->read(1))->toBe('d');

    $stream->seek(-2, SEEK_END);
    expect($stream->read(5))->toBe('ef');

    $stream->rewind();
    expect($stream->tell())->toBe(0)->and($stream->read(0))->toBe('');
});

it('rejects a seek before the start or with an unknown whence', function (int $offset, int $whence, string $message): void {
    expect(fn() => new Stream('abc')->seek($offset, $whence))->toThrow(StreamFailed::class, $message);
})->with([
    'negative' => [-1, SEEK_SET, 'Cannot seek the stream: the position would be before the start.'],
    'unknown whence' => [0, 42, 'Cannot seek the stream: whence must be SEEK_SET, SEEK_CUR or SEEK_END.'],
]);

it('rejects a negative read length', function (): void {
    expect(fn() => new Stream('abc')->read(-1))->toThrow(StreamFailed::class, 'Cannot read the stream: the length must not be negative.');
});

it('keeps the position when the first write opens a resource', function (): void {
    $stream = new Stream('hello');
    $stream->read(2);

    expect($stream->write('X'))->toBe(1)
        ->and($stream->tell())->toBe(3)
        ->and((string) $stream)->toBe('heXlo');
});

it('moves to a temporary file past 2 MB without losing data', function (): void {
    $stream = new Stream();
    $chunk = str_repeat('0123456789abcdef', 4096);

    for ($written = 0; $written < 3 * 1024 * 1024; $written += strlen($chunk)) {
        $stream->write($chunk);
    }

    $stream->rewind();

    expect($stream->getContents())->toBe(str_repeat($chunk, 48))
        ->and($stream->getSize())->toBe(3 * 1024 * 1024)
        ->and($stream->getMetadata('uri'))->toBe('php://temp/maxmemory:2097152')
        ->and($stream->getMetadata())->toHaveKey('mode');
});

it('reads through to a resource it adopted', function (): void {
    $resource = fopen('php://memory', 'w+b');
    fwrite($resource, 'abcdef');
    $stream = new Stream($resource);
    $stream->seek(1);

    expect($stream->read(2))->toBe('bc')
        ->and($stream->eof())->toBeFalse()
        ->and($stream->read(1))->toBe('d')
        ->and($stream->read(0))->toBe('');
});

it('throws on every operation after detach', function (Closure $operation, string $message): void {
    expect(fn() => $operation(detachedStream()))->toThrow(StreamFailed::class, $message);
})->with([
    'read' => [fn(Stream $stream) => $stream->read(1), 'Cannot read the stream: it has been detached.'],
    'write' => [fn(Stream $stream) => $stream->write('x'), 'Cannot write the stream: it has been detached.'],
    'seek' => [fn(Stream $stream) => $stream->seek(0), 'Cannot seek the stream: it has been detached.'],
    'tell' => [fn(Stream $stream) => $stream->tell(), 'Cannot tell the stream: it has been detached.'],
    'eof' => [fn(Stream $stream) => $stream->eof(), 'Cannot read the stream: it has been detached.'],
    'contents' => [fn(Stream $stream) => $stream->getContents(), 'Cannot read the stream: it has been detached.'],
]);

it('reports a detached stream as empty and unusable', function (): void {
    $stream = detachedStream();

    expect((string) $stream)->toBe('')
        ->and($stream->getSize())->toBeNull()
        ->and($stream->detach())->toBeNull()
        ->and($stream->isReadable() || $stream->isWritable() || $stream->isSeekable())->toBeFalse()
        ->and($stream->getMetadata())->toBe([])
        ->and($stream->getMetadata('uri'))->toBeNull();

    $stream->close();
});

it('closes its resource and then behaves as detached', function (): void {
    $resource = fopen('php://memory', 'r+b');
    $stream = new Stream($resource);
    $stream->close();

    expect(is_resource($resource))->toBeFalse()
        ->and(fn() => $stream->read(1))->toThrow(StreamFailed::class, 'Cannot read the stream: it has been detached.');
});

it('notices a resource closed behind its back', function (): void {
    $resource = fopen('php://memory', 'r+b');
    $stream = new Stream($resource);
    fclose($resource);

    expect(fn() => $stream->read(1))->toThrow(StreamFailed::class, 'Cannot read the stream: it has been closed.')
        ->and((string) $stream)->toBe('')
        ->and($stream->getSize())->toBeNull()
        ->and($stream->getMetadata())->toBe([]);
});

it('refuses to read a write-only resource', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'psr');
    $stream = new Stream(fopen($path, 'w'));

    expect($stream->isReadable())->toBeFalse()
        ->and(fn() => $stream->read(1))->toThrow(StreamFailed::class, 'Cannot read the stream: it is not readable.')
        ->and(fn() => $stream->getContents())->toThrow(StreamFailed::class, 'Cannot read the stream: it is not readable.')
        ->and((string) $stream)->toBe('');

    unlink($path);
});

it('treats a pipe as read-only and not seekable', function (): void {
    $stream = new Stream(popen('echo piped', 'r'));

    expect($stream->isSeekable())->toBeFalse()
        ->and($stream->isWritable())->toBeFalse()
        ->and($stream->isReadable())->toBeTrue()
        ->and(fn() => $stream->rewind())->toThrow(StreamFailed::class, 'Cannot seek the stream: it is not seekable.')
        ->and(fn() => $stream->write('x'))->toThrow(StreamFailed::class, 'Cannot write the stream: it is not writable.')
        ->and((string) $stream)->toBe("piped\n");
});

it('turns a PHP failure into StreamFailed without a warning', function (): void {
    $resource = fopen('php://memory', 'r+b');
    $stream = new Stream($resource);

    expect(fn() => $stream->seek(-5))->toThrow(StreamFailed::class, 'Cannot seek the stream: PHP reported a failure.');
});

it('reports the PHP error when a read or write fails', function (): void {
    $stream = new Stream(FailingWrapper::open());

    expect(fn() => $stream->read(1))->toThrow(StreamFailed::class, 'Cannot read the stream: disk on fire.')
        ->and(fn() => $stream->write('x'))->toThrow(StreamFailed::class, 'Cannot write the stream: disk full.')
        ->and($stream->getSize())->toBeNull();
});

it('exposes the failed operation', function (): void {
    try {
        detachedStream()->write('x');
    } catch (StreamFailed $exception) {
        expect($exception->operation)->toBe('write');
    }
});

it('rejects a body that is neither a string nor a stream resource', function (): void {
    expect(fn() => new Stream(42))->toThrow(InvalidStream::class, 'A stream needs a string or a stream resource; got int.');

    try {
        new Stream(new stdClass());
    } catch (InvalidStream $exception) {
        expect($exception->type)->toBe('stdClass');
    }
});

it('closes quietly when its resource was closed behind its back', function (): void {
    $resource = fopen('php://memory', 'r+b');
    $stream = new Stream($resource);
    fclose($resource);
    $stream->close();

    expect($stream->detach())->toBeNull();
});

it('knows the size only of files and temporary or memory streams', function (Closure $open, ?int $size): void {
    $stream = new Stream($open());

    expect($stream->getSize())->toBe($size)
        ->and($stream->getSize())->toBe($size);
})->with([
    'file' => [function (): mixed {
        $path = (string) tempnam(sys_get_temp_dir(), 'psr');
        file_put_contents($path, 'abc');

        return fopen($path, 'rb');
    }, 3],
    'memory' => [function (): mixed {
        $resource = fopen('php://memory', 'w+b');
        fwrite($resource, 'abcdef');

        return $resource;
    }, 6],
    'temp' => [function (): mixed {
        $resource = fopen('php://temp', 'w+b');
        fwrite($resource, 'abcd');

        return $resource;
    }, 4],
    'pipe' => [fn(): mixed => popen('printf hello', 'r'), null],
    'socket' => [fn(): mixed => stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)[0], null],
    'compressed file' => [function (): mixed {
        $path = (string) tempnam(sys_get_temp_dir(), 'psr');
        file_put_contents($path, gzencode(str_repeat('a', 1000)));

        return fopen('compress.zlib://' . $path, 'rb');
    }, null],
    'user-space file' => [fn(): mixed => SizedWrapper::open('file'), 5],
    'user-space pipe' => [fn(): mixed => SizedWrapper::open('fifo'), null],
]);

it('follows a regular file as it grows', function (): void {
    $stream = new Stream(fopen((string) tempnam(sys_get_temp_dir(), 'psr'), 'w+b'));

    expect($stream->getSize())->toBe(0);
    $stream->write('abc');
    expect($stream->getSize())->toBe(3);
    $stream->write('de');
    expect($stream->getSize())->toBe(5);
});

it('asks a stream wrapper for its stat only when the size is wanted', function (): void {
    SizedWrapper::$stats = 0;
    $stream = new Stream(SizedWrapper::open('file'));

    expect(SizedWrapper::$stats)->toBe(0)
        ->and($stream->getSize())->toBe(5)
        ->and(SizedWrapper::$stats)->toBe(1);
});

it('has no size once its resource is closed or detached', function (): void {
    $closed = new Stream(fopen((string) tempnam(sys_get_temp_dir(), 'psr'), 'w+b'));
    $closed->close();
    $detached = new Stream(fopen('php://memory', 'w+b'));
    $detached->detach();

    expect($closed->getSize())->toBeNull()->and($detached->getSize())->toBeNull();
});

it('reports a resource closed behind its back as neither readable, writable nor seekable', function (): void {
    $resource = fopen('php://memory', 'r+b');
    $stream = new Stream($resource);
    fclose($resource);

    expect($stream->isReadable())->toBeFalse()
        ->and($stream->isWritable())->toBeFalse()
        ->and($stream->isSeekable())->toBeFalse();
});
