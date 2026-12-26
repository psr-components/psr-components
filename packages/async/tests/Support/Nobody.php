<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use PsrComponents\Async\Channel;
use PsrComponents\Async\Internal\Queue;
use ReflectionProperty;

final class Nobody
{
    /** @param Channel<mixed> ...$channels */
    public static function waitsOn(Channel ...$channels): bool
    {
        foreach ($channels as $channel) {
            foreach (['senders', 'receivers'] as $name) {
                $queue = new ReflectionProperty(Channel::class, $name)->getValue($channel);

                if (!$queue instanceof Queue || !$queue->isEmpty()) {
                    return false;
                }
            }
        }

        return true;
    }
}
