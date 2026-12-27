<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use PsrComponents\Async\Task;

/**
 * @internal
 */
final class Budget
{
    public const int BYTES = 2_097_152;

    private int $moved = 0;

    public private(set) int $stored = 0;

    public function moved(int $bytes): void
    {
        $this->moved += $bytes;
    }

    public function stored(int $bytes): void
    {
        $this->stored += $bytes;
    }

    public function rest(): void
    {
        $this->moved = 0;
        $this->stored = 0;
    }

    public function pace(): bool
    {
        if ($this->moved <= self::BYTES && $this->stored <= self::BYTES) {
            return false;
        }

        do {
            $this->moved = max(0, $this->moved - self::BYTES);
            $this->stored = max(0, $this->stored - self::BYTES);
            Task::pass();
        } while ($this->moved > self::BYTES || $this->stored > self::BYTES);

        return true;
    }
}
