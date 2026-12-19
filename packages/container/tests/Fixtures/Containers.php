<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Closure;
use LogicException;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Container;
use Throwable;

final class Containers
{
    /**
     * @return array<string, array{Closure(array<string, mixed>=, ?EventDispatcherInterface=): Container}>
     */
    public static function modes(): array
    {
        return [
            'runtime' => [self::runtime(...)],
        ];
    }

    public static function failure(Closure $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $caught) {
            return $caught;
        }

        throw new LogicException('Expected an exception.');
    }

    /**
     * @param array<string, mixed> $definitions
     */
    public static function runtime(array $definitions = [], ?EventDispatcherInterface $dispatcher = null): Container
    {
        return new Container($definitions, dispatcher: $dispatcher);
    }
}
