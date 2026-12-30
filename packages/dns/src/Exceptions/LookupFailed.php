<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Exceptions;

use PsrComponents\Dns\Internal\Text;
use PsrComponents\Dns\ResolverExceptionInterface;
use PsrComponents\Dns\Type;
use RuntimeException;

final class LookupFailed extends RuntimeException implements ResolverExceptionInterface
{
    /**
     * @param list<array{server: string, outcome: string}> $tries
     */
    public function __construct(
        public readonly string $name,
        public readonly int $type,
        public readonly array $tries,
    ) {
        parent::__construct(sprintf(
            'No server gave a usable answer for %s (type %s): %s. Check the servers the resolver was given, or try again later.',
            Text::shown($name),
            Type::tryFrom($type)->name ?? (string) $type,
            $tries === [] ? 'no server was tried' : implode('; ', array_map(static fn(array $try): string => Text::shown($try['server'] . ': ' . $try['outcome']), $tries)),
        ));
    }
}
