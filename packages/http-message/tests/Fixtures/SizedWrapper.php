<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Fixtures;

final class SizedWrapper
{
    public static int $stats = 0;

    public mixed $context;

    private string $path = '';

    public static function open(string $kind): mixed
    {
        if (!in_array('sized', stream_get_wrappers(), true)) {
            stream_wrapper_register('sized', self::class);
        }

        return fopen('sized://' . $kind, 'rb');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->path = $path;

        return true;
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    /** @return array{mode: int, size: int} */
    public function stream_stat(): array
    {
        ++self::$stats;

        return $this->path === 'sized://file' ? ['mode' => 0o100644, 'size' => 5] : ['mode' => 0o010644, 'size' => 0];
    }
}
