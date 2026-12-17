<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Fixtures;

final class FailingWrapper
{
    public mixed $context;

    /** @var list<string> */
    public static array $unlinked = [];

    private string $path = '';

    private int $written = 0;

    public static function open(): mixed
    {
        self::register();

        return fopen('failing://disk', 'r+');
    }

    public static function register(): void
    {
        if (!in_array('failing', stream_get_wrappers(), true)) {
            stream_wrapper_register('failing', self::class);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->path = $path;

        return true;
    }

    public function stream_read(int $count): false
    {
        trigger_error('disk on fire', E_USER_WARNING);

        return false;
    }

    public function stream_write(string $data): int|false
    {
        if ($this->path === 'failing://short') {
            return $this->written++ === 0 ? 1 : 0;
        }

        trigger_error('disk full', E_USER_WARNING);

        return false;
    }

    public function unlink(string $path): bool
    {
        self::$unlinked[] = $path;

        return true;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_stat(): false
    {
        return false;
    }
}
