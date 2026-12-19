<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Closure;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Exceptions\InvalidDefinition;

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
            \is_object($value) => new Instance($value),
            default => throw new InvalidDefinition($id, \sprintf('is %s. Use a class name, a factory closure, an object, or new Autowire(...).', get_debug_type($value))),
        };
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
