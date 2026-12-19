<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Closure;
use LogicException;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\InvalidContainer;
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
        ];
    }

    /**
     * @param array<string, mixed> $definitions
     */
    public static function planned(array $definitions = [], ?EventDispatcherInterface $dispatcher = null): Container
    {
        $path = self::temporary();

        try {
            new Container($definitions)->writePlans($path, ['PsrComponents\\Container\\Tests\\Fixtures\\']);
        } catch (InvalidContainer) {
            return self::runtime($definitions, $dispatcher);
        }

        return new Container($definitions, $path, $dispatcher);
    }

    public static function temporary(): string
    {
        static $directory = null;

        if ($directory === null) {
            $directory = sys_get_temp_dir() . '/container-plans-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($directory);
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
