<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Exceptions;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final class BatchFailed extends RuntimeException implements ClientExceptionInterface
{
    /** @param non-empty-array<array-key, ClientExceptionInterface> $failures */
    public function __construct(public readonly array $failures, int $total)
    {
        $key = array_key_first($failures);
        $first = $failures[$key];
        $more = count($failures) - 1;

        parent::__construct(sprintf(
            '%d of %d requests failed: %s: %s%s. Read BatchFailed::$failures for each one.',
            count($failures),
            $total,
            $key,
            rtrim($first->getMessage(), '.'),
            $more > 0 ? sprintf(', and %d more', $more) : '',
        ), previous: $first);
    }
}
