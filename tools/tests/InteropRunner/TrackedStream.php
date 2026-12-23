<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Tests\InteropRunner;

final class TrackedStream
{
    public const string SCHEME = 'tracked';

    public static int $opened = 0;

    public static int $closed = 0;

    public static int $writes = 0;

    /** @var resource|null */
    public $context;

    /** @var resource */
    private $handle;

    public static function reset(): void
    {
        self::$opened = 0;
        self::$closed = 0;
        self::$writes = 0;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $handle = fopen(substr($path, \strlen(self::SCHEME . '://')), $mode);

        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;
        ++self::$opened;

        return true;
    }

    public function stream_write(string $data): int
    {
        ++self::$writes;

        return (int) fwrite($this->handle, $data);
    }

    public function stream_read(int $count): string
    {
        return (string) fread($this->handle, $count);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return (int) ftell($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
        ++self::$closed;
    }
}
