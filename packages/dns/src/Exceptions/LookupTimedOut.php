<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Exceptions;

use PsrComponents\Dns\Internal\Text;
use PsrComponents\Dns\ResolverExceptionInterface;
use PsrComponents\Dns\Type;
use RuntimeException;

final class LookupTimedOut extends RuntimeException implements ResolverExceptionInterface
{
    /**
     * @param list<array{server: string, outcome: string}> $tries
     */
    public function __construct(
        public readonly string $name,
        public readonly int $type,
        public readonly float $seconds,
        public readonly array $tries,
    ) {
        parent::__construct(sprintf(
            'No answer arrived for %s (type %s) within %s seconds: %s. Check that the servers are reachable, or allow more time.',
            Text::shown($name),
            Type::tryFrom($type)->name ?? (string) $type,
            $seconds,
            $tries === [] ? 'no server was tried' : implode('; ', array_map(static fn(array $try): string => Text::shown($try['server'] . ': ' . $try['outcome']), $tries)),
        ));
    }
}
