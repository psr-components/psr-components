<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
use PsrComponents\Http\Message\Exceptions\UploadedFileMoveFailed;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\Tests\Fixtures\FailingWrapper;
use PsrComponents\Http\Message\UploadedFile;

function uploadTarget(): string
{
    return sys_get_temp_dir() . '/' . uniqid('psr-upload-', true);
}

function uploadSource(string $contents): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'psr');
    file_put_contents($path, $contents);

    return $path;
}

it('describes the upload', function (): void {
    $file = new UploadedFile(new Stream('abc'), 3, UPLOAD_ERR_OK, 'a.txt', 'text/plain');

    expect($file->getSize())->toBe(3)
        ->and($file->getError())->toBe(UPLOAD_ERR_OK)
        ->and($file->getClientFilename())->toBe('a.txt')
        ->and($file->getClientMediaType())->toBe('text/plain')
        ->and((string) $file->getStream())->toBe('abc');
});

it('moves a file on disk and reads it lazily', function (): void {
    $source = uploadSource('from disk');
    $target = uploadTarget();
    $file = new UploadedFile($source, 9);

    expect((string) $file->getStream())->toBe('from disk');

    $file->moveTo($target);

    expect(file_get_contents($target))->toBe('from disk')
        ->and(file_exists($source))->toBeFalse();

    unlink($target);
});

it('copies a stream to the target', function (): void {
    $stream = new Stream(str_repeat('x', 20000));
    $stream->seek(5);
    $target = uploadTarget();

    new UploadedFile($stream, 20000)->moveTo($target);

    expect(filesize($target))->toBe(20000);

    unlink($target);
});

it('refuses a second move and the stream after a move', function (): void {
    $file = new UploadedFile(new Stream('once'), 4);
    $target = uploadTarget();
    $file->moveTo($target);

    expect(fn() => $file->moveTo(uploadTarget()))->toThrow(UploadedFileMoveFailed::class, 'The uploaded file is not available: it has already been moved.')
        ->and(fn() => $file->getStream())->toThrow(UploadedFileMoveFailed::class, 'The uploaded file is not available: it has already been moved.');

    unlink($target);
});

it('refuses a failed upload', function (): void {
    $file = new UploadedFile('', null, UPLOAD_ERR_NO_FILE);

    expect($file->getError())->toBe(UPLOAD_ERR_NO_FILE)
        ->and(fn() => $file->getStream())->toThrow(UploadedFileMoveFailed::class, 'The uploaded file is not available: the upload failed with error 4.')
        ->and(fn() => $file->moveTo(uploadTarget()))->toThrow(UploadedFileMoveFailed::class, 'The uploaded file is not available: the upload failed with error 4.');
});

it('reports a move that PHP cannot make', function (): void {
    $target = sys_get_temp_dir() . '/missing-' . uniqid() . '/file';

    try {
        new UploadedFile(new Stream('x'), 1)->moveTo($target);
        expect()->fail('moveTo() should have thrown');
    } catch (UploadedFileMoveFailed $exception) {
        expect($exception->target)->toBe($target)
            ->and($exception->getMessage())->toStartWith("Cannot move the uploaded file to \"{$target}\": ");
    }

    expect(fn() => new UploadedFile(uploadSource('x'), 1)->moveTo($target))->toThrow(UploadedFileMoveFailed::class);
});

it('reports a file on disk that cannot be opened', function (): void {
    expect(fn() => new UploadedFile('/no/such/upload', 1)->getStream())->toThrow(UploadedFileMoveFailed::class, 'The uploaded file is not available: ');
});

it('validates the error code and the target', function (): void {
    expect(fn() => new UploadedFile(new Stream(), 0, 42))->toThrow(InvalidUploadedFile::class, '42 is not an upload error code; use one of the UPLOAD_ERR_* constants.')
        ->and(fn() => new UploadedFile(new Stream(), 0)->moveTo(''))->toThrow(InvalidUploadedFile::class, 'moveTo() needs a target path; got an empty string.');

    try {
        new UploadedFile(new Stream(), 0, 42);
    } catch (InvalidUploadedFile $exception) {
        expect($exception->given)->toBe('42');
    }
});

it('fails and removes the partial file when a write fails or falls short', function (string $target, string $message): void {
    FailingWrapper::register();
    FailingWrapper::$unlinked = [];
    $file = new UploadedFile(new Stream('more than one byte'), 18);

    expect(fn() => $file->moveTo($target))->toThrow(UploadedFileMoveFailed::class, $message)
        ->and(FailingWrapper::$unlinked)->toBe([$target])
        ->and((string) $file->getStream())->toBe('more than one byte');
})->with([
    'failed write' => ['failing://disk', 'Cannot move the uploaded file to "failing://disk": disk full.'],
    'short write' => ['failing://short', 'Cannot move the uploaded file to "failing://short": the target accepted only part of the file.'],
]);

it('refuses to serialize a file on disk, which lasts only as long as the request', function (): void {
    $file = new UploadedFile('/tmp/php5Wx0aJ', 3, UPLOAD_ERR_OK, 'a.txt', 'text/plain');

    expect(fn(): string => serialize($file))->toThrow(Exception::class, "Serialization of 'PsrComponents\\Http\\Message\\UploadedFile' is not allowed for a file on disk")
        ->and(fn(): string => serialize(new ServerRequest('POST', '/')->withUploadedFiles(['f' => $file])))->toThrow(Exception::class, 'build the upload from a stream to serialize it');
});

it('serializes an upload built from a stream and checks what it unserializes', function (): void {
    $file = new UploadedFile(new Stream('abc'), 3, UPLOAD_ERR_OK, 'a.txt', 'text/plain');
    $payload = serialize($file);
    $copy = unserialize($payload);
    $tampered = static fn(string $from, string $to): string => str_replace($from, $to, $payload);

    expect($copy)->toBeInstanceOf(UploadedFile::class)
        ->and((string) $copy->getStream())->toBe('abc')
        ->and([$copy->getSize(), $copy->getError(), $copy->getClientFilename(), $copy->getClientMediaType()])->toBe([3, UPLOAD_ERR_OK, 'a.txt', 'text/plain'])
        ->and(fn(): mixed => unserialize($tampered('s:5:"error";i:0;', 's:5:"error";i:99;')))->toThrow(InvalidUploadedFile::class, '99 is not an upload error code')
        ->and(fn(): mixed => unserialize($tampered('s:5:"moved";b:0;', 's:5:"moved";i:0;')))->toThrow(Error::class, 'Invalid serialization data for PsrComponents\Http\Message\UploadedFile object')
        ->and(fn(): mixed => unserialize($tampered('s:4:"size";i:3;', 's:4:"size";s:1:"3";')))->toThrow(Error::class, 'Invalid serialization data')
        ->and(fn(): mixed => unserialize($tampered('s:14:"clientFilename";s:5:"a.txt";', 's:14:"clientFilename";i:1;')))->toThrow(Error::class, 'Invalid serialization data')
        ->and(fn(): mixed => unserialize($tampered('s:15:"clientMediaType";s:10:"text/plain";', 's:15:"clientMediaType";i:1;')))->toThrow(Error::class, 'Invalid serialization data');
});

it('refuses a crafted payload instead of opening the path it names', function (): void {
    $payload = sprintf('O:%d:"%s":2:{s:4:"path";s:11:"/etc/passwd";s:5:"error";i:0;}', strlen(UploadedFile::class), UploadedFile::class);

    expect(fn(): mixed => unserialize($payload))->toThrow(Error::class, 'Invalid serialization data for PsrComponents\Http\Message\UploadedFile object');
});
