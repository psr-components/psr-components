<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Internal;

use Closure;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Exceptions\InvalidMiddleware;

/**
 * @internal
 */
final class Entries
{
    /**
     * @param array<array-key, mixed> $entries
     * @return list<MiddlewareInterface|Closure>
     */
    public static function normalise(array $entries, ?ContainerInterface $container): array
    {
        $normalised = [];
        $position = 0;

        foreach ($entries as $key => $entry) {
            if ($key !== $position) {
                throw new InvalidMiddleware($position, self::describe($entry), \sprintf('has the key %s. Pass the middleware as a list.', var_export($key, true)));
            }

            $normalised[] = match (true) {
                $entry instanceof MiddlewareInterface, $entry instanceof Closure => $entry,
                \is_string($entry) && $container instanceof ContainerInterface => new Lazy($container, $entry, $position),
                \is_string($entry) => throw new InvalidMiddleware($position, $entry, 'is a container ID, but the pipeline has no container. Pass container: to new Pipeline().'),
                default => throw new InvalidMiddleware($position, self::describe($entry), 'is not middleware. Pass a MiddlewareInterface, a closure that takes the request and the next handler, or a class name with container: set.'),
            };

            $position++;
        }

        return $normalised;
    }

    /**
     * @param list<MiddlewareInterface|Closure> $entries
     */
    public static function chain(array $entries, RequestHandlerInterface $terminal): RequestHandlerInterface
    {
        $next = $terminal;

        for ($position = \count($entries) - 1; $position >= 0; $position--) {
            $entry = $entries[$position];
            $next = $entry instanceof Closure ? new ClosureStep($entry, $next, $position) : new Step($entry, $next);
        }

        return $next;
    }

    public static function returned(int $position, mixed $value): InvalidMiddleware
    {
        return new InvalidMiddleware($position, 'Closure', \sprintf('returned %s, not a ResponseInterface. Return the response from $next->handle(), or build one.', get_debug_type($value)));
    }

    public static function describe(mixed $entry): string
    {
        return \is_string($entry) ? $entry : get_debug_type($entry);
    }
}
