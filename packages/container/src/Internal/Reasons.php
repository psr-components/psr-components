<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

/**
 * @internal
 */
final class Reasons
{
    public static function builtin(string $name): string
    {
        return \sprintf('the parameter has no default and no type the container can build. Pass it with new Autowire(%s: ...) or define a factory.', $name);
    }

    public static function unbound(string $class, string $why): string
    {
        return \sprintf('%s %s with no definition. Add a definition for it, such as %s::class => SomeImplementation::class.', $class, $why, $class);
    }

    public static function missing(string $id, string $why): string
    {
        return \sprintf('%s. Add a definition for it, such as %s::class => SomeImplementation::class, or ask for a concrete class', $why, $id);
    }

    public static function concrete(string $class, string $why): string
    {
        return \sprintf("%s %s, so it can't be autowired. Point the definition at a concrete class.", $class, $why);
    }

    /**
     * @param list<string> $names
     */
    public static function arguments(array $names, string $class): string
    {
        return \sprintf('Autowire names %s, which %s has no constructor parameter for. Use the parameter names of %s::__construct().', implode(', ', $names), $class, $class);
    }

    public static function lazy(string $class, string $why): string
    {
        return \sprintf('PHP could not make %s lazy: %s Remove Lazy from its definition.', $class, $why);
    }
}
