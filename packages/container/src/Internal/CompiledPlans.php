<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use PsrComponents\Container\Container;

/**
 * @internal
 */
interface CompiledPlans
{
    /**
     * @return array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>
     */
    public static function recipes(): array;

    /**
     * @return array<string, array{int, bool, ?array<string, true>, class-string, bool, ?list<string>}>
     */
    public static function builders(): array;

    /**
     * @param array<string, mixed> $given
     */
    public static function build(int $builder, Resolver $resolver, Container $root, Container $container, ?Instances $scope, Frames $frames, array $given): object;
}
