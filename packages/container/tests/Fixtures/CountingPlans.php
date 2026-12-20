<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Override;
use PsrComponents\Container\Container;
use PsrComponents\Container\Internal\CompiledPlans;
use PsrComponents\Container\Internal\Frames;
use PsrComponents\Container\Internal\Instances;
use PsrComponents\Container\Internal\Resolver;

final class CountingPlans implements CompiledPlans
{
    /** @var class-string<CompiledPlans> */
    public static string $plans = CompiledPlans::class;

    /** @var list<string> */
    public static array $built = [];

    #[Override]
    public static function recipes(): array
    {
        return self::$plans::recipes();
    }

    #[Override]
    public static function builders(): array
    {
        return self::$plans::builders();
    }

    #[Override]
    public static function build(int $builder, Resolver $resolver, Container $root, Container $container, ?Instances $scope, Frames $frames, array $given): object
    {
        $service = self::$plans::build($builder, $resolver, $root, $container, $scope, $frames, $given);
        self::$built[] = $service::class;

        return $service;
    }
}
