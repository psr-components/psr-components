<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Tests\InteropRunner;

final class ShortWriteStream
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        return max(0, \strlen($data) - 1);
    }

    public function stream_close(): void {}

    public function url_stat(string $path, int $flags): false
    {
        return false;
    }
}
