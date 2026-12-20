<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Exceptions\InvalidHeader;
use PsrComponents\Http\Message\Exceptions\InvalidParsedBody;
use PsrComponents\Http\Message\Exceptions\InvalidStream;
use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
use PsrComponents\Http\Message\Exceptions\InvalidUri;
use PsrComponents\Http\Message\Exceptions\StreamFailed;
use PsrComponents\Http\Message\Exceptions\UploadedFileMoveFailed;

it('carries the reason it was given', function (): void {
    expect(new StreamFailed('read', reason: 'it is not readable')->reason)->toBe('it is not readable')
        ->and(new UploadedFileMoveFailed('/tmp/x', reason: 'disk full')->reason)->toBe('disk full')
        ->and(new UploadedFileMoveFailed(null, 'it has already been moved')->target)->toBeNull()
        ->and(new InvalidUploadedFile('42', reason: '42 is not an upload error code.')->reason)->toBe('42 is not an upload error code.')
        ->and(new InvalidUri('x', 'port', reason: 'use a number from 0 to 65535')->reason)->toBe('use a number from 0 to 65535')
        ->and(new InvalidHeader('X-Id', type: 'an empty array')->type)->toBe('an empty array');
});

it('says what to do next', function (Closure $make, string $message): void {
    expect($make()->getMessage())->toBe($message);
})->with([
    'stream failed' => [static fn(): Throwable => new StreamFailed('write', 'it is not writable'), "Cannot write the stream: it is not writable. Check isReadable(), isWritable() or isSeekable() first, and don't use a stream after close() or detach()."],
    'upload not available' => [static fn(): Throwable => new UploadedFileMoveFailed(null, 'it has already been moved'), 'The uploaded file is not available: it has already been moved. Check getError() before using it, and move it only once.'],
    'upload not moved' => [static fn(): Throwable => new UploadedFileMoveFailed('/tmp/x', 'disk full'), 'Cannot move the uploaded file to "/tmp/x": disk full. Check that the directory exists and that PHP can write to it.'],
    'parsed body' => [static fn(): Throwable => new InvalidParsedBody('int'), 'A parsed body must be null, an array or an object; got int. Decode the body first, such as with json_decode($body, true), or pass null.'],
    'stream' => [static fn(): Throwable => new InvalidStream('int'), 'A stream needs a string or a stream resource; got int. Pass the body as a string, or a resource from fopen().'],
]);

it('escapes control characters in what it was given', function (Closure $make, string $shown): void {
    expect($make()->getMessage())->toContain($shown)->not->toMatch('/[\x00-\x1f\x7f]/');
})->with([
    'stream failed' => [static fn(): Throwable => new StreamFailed('read', "fread(): \"a\nb\""), '"a\\nb"'],
    'upload target' => [static fn(): Throwable => new UploadedFileMoveFailed("/tmp/a\nb", "rename(\"a\nb\") failed"), 'to "/tmp/a\\nb": rename("a\\nb") failed'],
    'uploaded file' => [static fn(): Throwable => new InvalidUploadedFile('string', "got string at \"a\nb\"."), '"a\\nb"'],
    'uri' => [static fn(): Throwable => new InvalidUri('x', 'host', "it holds \"a\nb\""), '"a\\nb"'],
]);

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Http\\Message\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
