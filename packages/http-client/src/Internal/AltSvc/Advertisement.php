<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\AltSvc;

/**
 * @internal
 */
final readonly class Advertisement
{
    /** @param list<Alternative> $alternatives */
    public function __construct(
        public bool $clear,
        public array $alternatives,
    ) {}
}
