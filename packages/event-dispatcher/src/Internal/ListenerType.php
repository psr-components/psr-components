<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Internal;

use Closure;
use PsrComponents\EventDispatcher\Exceptions\InvalidListener;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * @internal
 */
final class ListenerType
{
    /** @return list<string> */
    public static function of(ReflectionFunctionAbstract $function, string $listener): array
    {
        $parameters = $function->getParameters();

        if ($parameters === []) {
            throw new InvalidListener($listener, 'takes no parameter; give it one parameter typed with the event class it handles');
        }

        self::arity($function, $listener);

        $type = $parameters[0]->getType();
        $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        $types = [];

        foreach ($members as $member) {
            if ($member instanceof ReflectionIntersectionType) {
                throw new InvalidListener($listener, 'has an intersection type; type it with one class or interface, or register it with listenTo()');
            }

            if (!$member instanceof ReflectionNamedType || $member->getName() === 'mixed') {
                throw new InvalidListener($listener, 'has an untyped first parameter; type it with the event class it handles, or object for every event');
            }

            $name = $member->getName();

            if ($name === 'null') {
                continue;
            }

            if ($name === 'object') {
                return ['object'];
            }

            if ($name === 'self') {
                $name = self::scope($function) ?? $name;
            }

            if ($member->isBuiltin()) {
                throw new InvalidListener($listener, "has a first parameter of type {$name}, which is not a class; type it with the event class it handles");
            }

            $types[] = self::known($name, $listener);
        }

        return $types;
    }

    public static function accepts(ReflectionFunctionAbstract $function, string $event, string $listener): void
    {
        $parameters = $function->getParameters();

        if ($parameters === []) {
            throw new InvalidListener($listener, 'takes no parameter; give it one parameter typed with the event class it handles');
        }

        self::arity($function, $listener);

        $type = $parameters[0]->getType();

        if ($type === null) {
            return;
        }

        foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
            if (self::receives($function, $member, $event)) {
                return;
            }
        }

        if ($type instanceof ReflectionNamedType && $type->isBuiltin()) {
            throw new InvalidListener($listener, "has a first parameter of type {$type->getName()}, which is not a class; type it with the event class it handles");
        }

        throw new InvalidListener($listener, "has a first parameter of type {$type}, which cannot receive every {$event}; widen the parameter type or register it for a narrower class");
    }

    public static function arity(ReflectionFunctionAbstract $function, string $listener): void
    {
        $required = $function->getNumberOfRequiredParameters();

        if ($required > 1) {
            throw new InvalidListener($listener, "requires {$required} parameters, but a dispatcher passes only the event; make the others optional");
        }
    }

    public static function known(string $class, string $listener): string
    {
        if (!class_exists($class) && !interface_exists($class)) {
            throw new InvalidListener($listener, "listens to {$class}, which is not a class or interface; check the name and that it autoloads");
        }

        return $class;
    }

    public static function describe(callable $listener): string
    {
        $function = new ReflectionFunction(Closure::fromCallable($listener));

        if (str_starts_with($function->getName(), '{closure')) {
            return "closure at {$function->getFileName()}:{$function->getStartLine()}";
        }

        $class = $function->getClosureScopeClass();

        return $class instanceof ReflectionClass ? "{$class->getName()}::{$function->getName()}" : $function->getName();
    }

    private static function receives(ReflectionFunctionAbstract $function, ReflectionType $member, string $event): bool
    {
        if ($member instanceof ReflectionNamedType && in_array($member->getName(), ['mixed', 'object'], true)) {
            return true;
        }

        foreach ($member instanceof ReflectionIntersectionType ? $member->getTypes() : [$member] as $part) {
            if (!$part instanceof ReflectionNamedType || $part->isBuiltin()) {
                return false;
            }

            $name = $part->getName() === 'self' ? self::scope($function) ?? 'self' : $part->getName();

            if (!class_exists($name) && !interface_exists($name) || !is_a($event, $name, true)) {
                return false;
            }
        }

        return true;
    }

    private static function scope(ReflectionFunctionAbstract $function): ?string
    {
        return $function instanceof ReflectionMethod ? $function->getDeclaringClass()->getName() : $function->getClosureScopeClass()?->getName();
    }
}
