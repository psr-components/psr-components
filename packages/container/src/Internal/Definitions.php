<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Closure;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Exceptions\InvalidDefinition;
use PsrComponents\Container\Scoped;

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
            $value instanceof Scoped => self::scoped($id, $value),
            \is_object($value) => new Instance($value),
            default => throw new InvalidDefinition($id, \sprintf('is %s. Use a class name, a factory closure, an object, or new Autowire(...).', get_debug_type($value))),
        };
    }

    private static function scoped(string $id, Scoped $scoped): Factory|Autowired
    {
        $inner = $scoped->definition;

        if ($inner instanceof Closure) {
            return new Factory($inner, true);
        }

        if ($inner instanceof Autowire) {
            $autowired = self::autowire($id, $inner);

            return new Autowired($autowired->class, $autowired->arguments, true);
        }

        throw new InvalidDefinition($id, $inner === null
            ? 'uses new Scoped() without a definition. Scoped needs a definition when used in a definition array, such as new Scoped(fn () => ...); to make a class scoped, mark it with #[Scoped].'
            : \sprintf('wraps the class name %s in Scoped. Mark %s with #[Scoped] instead, or wrap new Autowire(%s::class).', $inner, $inner, $inner));
    }

    private static function autowire(string $id, Autowire $autowire): Autowired
    {
        $arguments = [];

        foreach ($autowire->arguments as $name => $argument) {
            if (\is_int($name)) {
                throw new InvalidDefinition($id, "passes a positional argument to Autowire. Name each argument after its constructor parameter, such as new Autowire(dsn: 'sqlite::memory:').");
            }

            $arguments[$name] = $argument;
        }

        return new Autowired(ltrim($autowire->class ?? $id, '\\'), $arguments);
    }
}
