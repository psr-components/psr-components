<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Record\Soa;
use PsrComponents\Dns\RecordInterface;
use Throwable;

/** @internal */
final class Lifetime
{
    private const int ANSWER = 86_400;

    private const int NEGATIVE = 3_600;

    private const int FAILED = 5;

    private const int SILENT = 1;

    /** @param list<RecordInterface> $chain */
    public static function of(?Message $reply, ?Throwable $failure, array $chain): int
    {
        if ($failure instanceof Throwable || !$reply instanceof Message) {
            return match (true) {
                $failure instanceof LookupTimedOut => self::SILENT,
                $failure instanceof LookupFailed => self::FAILED,
                default => 0,
            };
        }

        if ($reply->rcode !== 0 && $reply->rcode !== 3) {
            return 0;
        }

        $least = min([self::ANSWER, ...array_map(static fn(RecordInterface $record): int => $record->ttl, $chain)]);

        if (array_any($chain, static fn(RecordInterface $record): bool => $reply->type === 255 || $record->type === $reply->type)) {
            return $least;
        }

        foreach ($reply->authority as $record) {
            if ($record instanceof Soa) {
                return min($least, self::NEGATIVE, $record->ttl, $record->minimum);
            }
        }

        return 0;
    }
}
