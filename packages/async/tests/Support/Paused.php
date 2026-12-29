<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

final class Paused
{
    /** @param list<int> $before */
    public static function milliseconds(int $least, int $most, array $before): ?int
    {
        $last = $before === [] ? null : $before[array_key_last($before)];

        foreach ($last === null ? [1] : [min($last * 2, 50), 1] as $milliseconds) {
            if ($milliseconds * 1_000_000 >= $least && $milliseconds * 1_000_000 <= $most) {
                return $milliseconds;
            }
        }

        return $least < 500_000 ? null : intdiv($least + 500_000, 1_000_000);
    }
}
