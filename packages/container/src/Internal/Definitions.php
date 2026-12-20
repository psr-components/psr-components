<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Closure;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Exceptions\InvalidDefinition;
use PsrComponents\Container\Lazy;
use PsrComponents\Container\Scoped;

/**
 * @internal
 */
final class Definitions
{
    /**
     * @param array<array-key, mixed> $definitions
     * @return array<string, Alias|Factory|Instance|Autowired>
     */
    public static function normalise(array $definitions): array
    {
        $normalised = [];

        foreach ($definitions as $id => $value) {
            if (\is_int($id)) {
                throw new InvalidDefinition((string) $id, 'has an integer key. Key each definition by a class or interface name, such as LoggerInterface::class => FileLogger::class.');
            }

            $id = ltrim($id, '\\');
            $normalised[$id] = self::one($id, $value);
        }

        return $normalised;
    }

    private static function one(string $id, mixed $value): Alias|Factory|Instance|Autowired
    {
        return match (true) {
            \is_string($value) => strcasecmp(ltrim($value, '\\'), $id) === 0
                ? new Autowired($id)
                : new Alias(ltrim($value, '\\')),
            $value instanceof Closure => new Factory($value),
            $value instanceof Autowire => self::autowire($id, $value),
            $value instanceof Scoped, $value instanceof Lazy => self::wrapped($id, $value),
            \is_object($value) => new Instance($value),
            default => throw new InvalidDefinition($id, \sprintf('is %s. Use a class name, a factory closure, an object, or new Autowire(...).', get_debug_type($value))),
        };
    }

    private static function wrapped(string $id, Scoped|Lazy $wrapper): Factory|Autowired
    {
        $scoped = false;
        $lazy = false;
        $inner = $wrapper;

        while ($inner instanceof Scoped || $inner instanceof Lazy) {
            $name = $inner instanceof Scoped ? 'Scoped' : 'Lazy';

            if ($inner instanceof Scoped ? $scoped : $lazy) {
                throw new InvalidDefinition($id, \sprintf('wraps %s twice. Wrap the definition in %s once.', $name, $name));
            }

            $scoped = $scoped || $inner instanceof Scoped;
            $lazy = $lazy || $inner instanceof Lazy;
            $inner = $inner->definition;
        }

        $attributes = implode(' and ', array_filter([$scoped ? '#[Scoped]' : null, $lazy ? '#[Lazy]' : null]));

        if ($inner instanceof Closure) {
            if ($lazy) {
                throw new InvalidDefinition($id, 'wraps a factory in Lazy. The container can only make autowired classes lazy, so have the factory return a lazy object itself, such as with ReflectionClass::newLazyGhost().');
            }

            return new Factory($inner, $scoped);
        }

        if ($inner instanceof Autowire) {
            $autowired = self::autowire($id, $inner);

            return new Autowired($autowired->class, $autowired->arguments, $scoped, $lazy);
        }

        throw new InvalidDefinition($id, $inner === null
            ? \sprintf('uses a wrapper without a definition. A wrapper in a definition array needs a definition, such as new Autowire(...); to mark a class, use %s on the class itself.', $attributes)
            : \sprintf('wraps the class name %s. Mark %s with %s instead, or wrap Autowire::of(%s::class).', $inner, $inner, $attributes, $inner));
    }

    private static function autowire(string $id, Autowire $autowire): Autowired
    {
        $arguments = [];

        foreach ($autowire->arguments as $name => $argument) {
            if (\is_int($name)) {
                throw new InvalidDefinition($id, "passes a positional argument to Autowire. Name each argument after its constructor parameter, such as new Autowire(dsn: 'sqlite::memory:'), and build another class with Autowire::of(Other::class, ...).");
            }

            $arguments[$name] = $argument;
        }

        return new Autowired(ltrim($autowire->class ?? $id, '\\'), $arguments);
    }
}
