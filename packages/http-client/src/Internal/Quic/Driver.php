<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic;

use Closure;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Runtime;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Io\Ready;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

/**
 * @internal
 */
final class Driver
{
    /** @param Closure(): bool $done */
    public static function until(QuicConnection $connection, Closure $done, Deadline $deadline, ?Condition $kick = null): void
    {
        while (self::processed($connection, $done) && !$done()) {
            if ($deadline->passed()) {
                throw new Failure(NetworkFailure::Timeout, "the timeout passed while waiting for the server over QUIC. Raise the client's timeout if the server is slow to answer.");
            }

            $timer = $connection->nextTimer();

            if (Runtime::running()) {
                Ready::readable($connection->socket(), $timer === null ? $deadline->remaining() : min($deadline->remaining(), $timer), $kick);

                continue;
            }

            try {
                Loop::running()->readable($connection->socket(), $timer === null ? $deadline : $deadline->earlier(Deadline::in($timer)));
            } catch (Failure) {
            }
        }
    }

    /** @param Closure(): bool $done */
    private static function processed(QuicConnection $connection, Closure $done): bool
    {
        try {
            $connection->process();
        } catch (Failure $failure) {
            try {
                $satisfied = $done();
            } catch (Throwable) {
                throw $failure;
            }

            return $satisfied ? false : throw $failure;
        }

        return true;
    }
}
