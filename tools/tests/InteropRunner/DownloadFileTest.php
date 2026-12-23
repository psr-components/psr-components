<?php

declare(strict_types=1);

use PsrComponents\Tools\InteropRunner\DownloadFile;

it('opens the download path in the mode it is given, whatever file it is asked to open', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'download');
    $stream = new DownloadFile($path)->createStreamFromFile('php://temp/maxmemory:2097152', 'w+b');
    $stream->write('body');
    $stream->rewind();
    $read = $stream->getContents();
    $stream->close();
    $written = file_get_contents($path);
    unlink($path);

    expect([$read, $written])->toBe(['body', 'body']);
});

it('creates a stream on the download file with the given content, and adopts a resource as it is', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'download');
    $files = new DownloadFile($path);
    $files->createStream('content')->close();
    $written = file_get_contents($path);
    unlink($path);
    $resource = fopen('php://memory', 'w+b');
    $adopted = $files->createStreamFromResource($resource);
    $adopted->write('memory');
    $adopted->rewind();

    expect($written)->toBe('content')
        ->and($adopted->getContents())->toBe('memory')
        ->and($adopted->detach())->toBe($resource);
});

it('opens the download path for reading when asked for read mode', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'download');
    file_put_contents($path, 'existing');
    $stream = new DownloadFile($path)->createStreamFromFile('ignored');
    $read = $stream->getContents();
    $stream->close();
    unlink($path);

    expect($read)->toBe('existing');
});

it('names the download path and the reason when it cannot be opened', function (): void {
    $directory = sys_get_temp_dir() . '/psr-components-download-' . bin2hex(random_bytes(4));
    mkdir($directory);
    $open = static fn(): mixed => new DownloadFile($directory)->createStreamFromFile('ignored', 'w+b');
    $failure = null;

    try {
        $open();
    } catch (RuntimeException $failure) {
    }

    rmdir($directory);

    expect($failure)->toBeInstanceOf(RuntimeException::class)
        ->and($failure?->getMessage())->toContain($directory)
        ->and($failure?->getMessage())->toContain('Is a directory');
});

it('closes every stream it opened, and tolerates one already closed', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'download');
    $files = new DownloadFile($path);
    $first = $files->createStream('one');
    $second = $files->createStreamFromFile('ignored', 'w+b');
    $second->close();
    $files->close();
    $files->close();
    unlink($path);

    expect($first->detach())->toBeNull()
        ->and($second->detach())->toBeNull();
});
