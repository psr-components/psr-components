<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\AckTracker;

final class AckTrackers
{
    /**
     * @param list<int> $numbers
     */
    public static function with(array $numbers, int $now = 0): AckTracker
    {
        $tracker = new AckTracker();
        foreach ($numbers as $number) {
            $tracker->received($number, true, $now);
        }

        return $tracker;
    }
}
