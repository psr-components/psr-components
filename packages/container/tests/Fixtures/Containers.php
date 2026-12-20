<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Closure;
use LogicException;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Container;
use PsrComponents\Container\Internal\Classes;
use PsrComponents\Container\Internal\CompiledPlans;
use PsrComponents\Container\Internal\Definitions;
use PsrComponents\Container\Internal\Plan;
use PsrComponents\Container\Internal\PlanFile;
use PsrComponents\Container\Internal\Reflector;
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
            'planned' => [self::planned(...)],
            'compiled' => [self::compiled(...)],
        ];
    }

    /**
     * @param array<string, mixed> $definitions
     */
    public static function planned(array $definitions = [], ?EventDispatcherInterface $dispatcher = null): Container
    {
        return new Container($definitions, self::plans(), $dispatcher);
    }

    /**
     * @param array<string, mixed> $definitions
     */
    public static function compiled(array $definitions = [], ?EventDispatcherInterface $dispatcher = null): Container
    {
        $path = self::temporary();
        PlanFile::write($path, self::recipes(), Definitions::normalise($definitions));

        return new Container($definitions, $path, $dispatcher);
    }

    public static function plans(): string
    {
        static $path = null;

        if ($path === null) {
            $path = self::temporary();
            PlanFile::write($path, self::recipes());
        }

        return $path;
    }

    /**
     * @return array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>
     */
    public static function recipes(string ...$classes): array
    {
        static $all = null;

        if ($classes === []) {
            $all ??= self::recipes(...Classes::under('PsrComponents\\Container\\Tests\\Fixtures\\'));

            return $all;
        }

        $recipes = [];

        foreach ($classes as $class) {
            $plan = Reflector::plan($class);

            if ($plan instanceof Plan) {
                $recipes[$plan->class] = $plan->export();
            }
        }

        return $recipes;
    }

    public static function generated(Throwable $failure): bool
    {
        foreach (($failure->getPrevious() ?? $failure)->getTrace() as $frame) {
            if (isset($frame['class']) && is_subclass_of($frame['class'], CompiledPlans::class)) {
                return true;
            }
        }

        return false;
    }

    public static function temporary(): string
    {
        static $directory = null;

        if ($directory === null) {
            $directory = sys_get_temp_dir() . '/container-plans-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($directory, 0o700);
            register_shutdown_function(static function () use ($directory): void {
                foreach (glob($directory . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }

                rmdir($directory);
            });
        }

        return $directory . '/' . bin2hex(random_bytes(6)) . '.php';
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
