<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use PsrComponents\Container\Lazy;
use PsrComponents\Container\Scoped;
use ReflectionClass;
use ReflectionNamedType;

/**
 * @internal
 */
final class Reflector
{
    public static function name(string $id): ?string
    {
        return class_exists($id) || interface_exists($id) ? new ReflectionClass($id)->getName() : null;
    }

    public static function plan(string $id): Plan|string
    {
        if (!class_exists($id) && !interface_exists($id) && !enum_exists($id)) {
            return 'is not a class';
        }

        $class = new ReflectionClass($id);

        if (!$class->isInstantiable()) {
            return match (true) {
                $class->isInterface() => 'is an interface',
                $class->isEnum() => 'is an enum',
                $class->isAbstract() => 'is abstract',
                default => 'has a non-public constructor',
            };
        }

        $parameters = [];

        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }

            $type = $parameter->getType();
            $parameters[] = [
                $parameter->getName(),
                $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null,
                $type === null ? 'mixed' : (string) $type,
                $parameter->isOptional(),
            ];
        }

        return new Plan($class->getName(), $parameters, $class->getAttributes(Lazy::class) !== [], $class->getAttributes(Scoped::class) !== []);
    }
}
