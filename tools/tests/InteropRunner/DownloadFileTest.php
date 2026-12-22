<?php

declare(strict_types=1);

use PsrComponents\Tools\InteropRunner\DownloadFile;

it('opens the download file for writing whatever file it is asked to open', function (): void {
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
