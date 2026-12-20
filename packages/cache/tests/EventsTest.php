<?php

declare(strict_types=1);

use PsrComponents\Cache\Events\CacheWriteFailed;
use PsrComponents\Cache\Events\Operation;
use PsrComponents\Cache\Events\ValueComputed;

it('names each write that can fail', function (): void {
    expect(array_map(static fn(Operation $operation): string => $operation->name, Operation::cases()))
        ->toBe(['Save', 'Commit', 'Delete', 'Clear', 'InvalidateTags'])
        ->and(new CacheWriteFailed('app', ['k'], Operation::Commit)->operation)->toBe(Operation::Commit);
});

it('reports compute time in seconds', function (): void {
    expect(new ValueComputed('app', 'k', 0.25, false)->seconds)->toBe(0.25);
});
