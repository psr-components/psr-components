<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Fixtures;

final class FailingWrapper
{
    public mixed $context;

    public static function open(): mixed
    {
        if (!in_array('failing', stream_get_wrappers(), true)) {
            stream_wrapper_register('failing', self::class);
        }

        return fopen('failing://disk', 'r+');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): false
    {
        trigger_error('disk on fire', E_USER_WARNING);

        return false;
    }

    public function stream_write(string $data): false
    {
        trigger_error('disk full', E_USER_WARNING);

        return false;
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
