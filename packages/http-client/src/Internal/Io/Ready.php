<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Io;
use PsrComponents\Http\Client\NetworkFailure;

/**
 * @internal
 */
final readonly class Ready
{
    public const float LONGEST = 9_223_372_036.0;

    /** @param resource $socket */
    public static function readable(mixed $socket, float $seconds, ?Condition $or = null): bool
    {
        try {
            return Io::readable($socket, min($seconds, self::LONGEST), $or);
        } catch (DescriptorLimit|InvalidOption $error) {
            throw self::failure($error);
        }
    }

    /** @param resource $socket */
    public static function writable(mixed $socket, float $seconds, ?Condition $or = null): bool
    {
        try {
            return Io::writable($socket, min($seconds, self::LONGEST), $or);
        } catch (DescriptorLimit|InvalidOption $error) {
            throw self::failure($error);
        }
    }

    private static function failure(DescriptorLimit|InvalidOption $error): Failure|InvalidOption
    {
        if ($error instanceof DescriptorLimit) {
            return new Failure(NetworkFailure::Connect, sprintf('the socket has descriptor %d or higher, which is beyond what stream_select() can watch. PHP 8.6 lifts this limit; on PHP 8.5, keep fewer files and sockets open', $error->limit), previous: $error);
        }

        return $error->option === 'stream' ? new Failure(NetworkFailure::Closed, 'the socket was closed before the client could wait on it', previous: $error) : $error;
    }
}
