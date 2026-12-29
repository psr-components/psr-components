<?php

declare(strict_types=1);

use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\ResolverInterface;

it('is satisfied by a readonly record with four public properties', function (): void {
    $record = new readonly class ('a.example', 1, 60, "\x7f\0\0\1") implements RecordInterface {
        public function __construct(
            #[\Override]
            public string $name,
            #[\Override]
            public int $type,
            #[\Override]
            public int $ttl,
            #[\Override]
            public string $data,
        ) {}
    };

    expect($record)->toBeInstanceOf(RecordInterface::class);
    $properties = array_map(static fn(ReflectionProperty $property): string => $property->getName(), new ReflectionClass(RecordInterface::class)->getProperties());
    expect($properties)->toBe(['name', 'type', 'ttl', 'data']);
});

it('has exactly resolve() and query()', function (): void {
    $resolver = new class implements ResolverInterface {
        #[\Override]
        public function resolve(string $name): array
        {
            return ['192.0.2.1'];
        }

        #[\Override]
        public function query(string $name, int $type): array
        {
            return [];
        }
    };

    $methods = array_map(static fn(ReflectionMethod $method): string => $method->getName(), new ReflectionClass(ResolverInterface::class)->getMethods());
    expect($resolver)->toBeInstanceOf(ResolverInterface::class)->and($methods)->toBe(['resolve', 'query']);
});
