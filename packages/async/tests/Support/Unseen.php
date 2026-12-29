<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

final class Unseen
{
    /** @var list<string> */
    public static array $unlinked = [];

    /** @var resource|null */
    public mixed $context = null;

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return false;
    }

    public function unlink(string $path): bool
    {
        self::$unlinked[] = $path;

        return true;
    }
}
