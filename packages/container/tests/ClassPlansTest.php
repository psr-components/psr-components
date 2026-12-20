<?php

declare(strict_types=1);

use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\PlanFileNotReadable;
use PsrComponents\Container\Exceptions\PlanFileNotWritable;
use PsrComponents\Container\Internal\CompiledPlans;
use PsrComponents\Container\Tests\Fixtures\Checkout;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CurrentUser;
use PsrComponents\Container\Tests\Fixtures\Detonator;
use PsrComponents\Container\Tests\Fixtures\Profile;
use PsrComponents\Container\Tests\Fixtures\Timer;

function autoloaded(string $class, string $path): void
{
    spl_autoload_register(static function (string $name) use ($class, $path): void {
        if ($name === $class) {
            require $path;
        }
    });
}

it('writes the plans as a class for the autoloader and builds from it', function (string $class): void {
    $path = Containers::temporary();
    $report = new Container()->writePlans($path, [Checkout::class, Detonator::class, Profile::class], $class);
    autoloaded(ltrim($class, '\\'), $path);
    $container = new Container(plansClass: $class);
    $source = (string) file_get_contents($path);

    expect(is_subclass_of(ltrim($class, '\\'), CompiledPlans::class))->toBeTrue()
        ->and(array_keys(ltrim($class, '\\')::recipes()))->toBe($report->planned)
        ->and($source)->not->toContain('class_exists')
        ->and($source)->not->toContain("\nreturn ")
        ->and($container->get(Checkout::class))->toBeInstanceOf(Checkout::class)
        ->and($container->get(Checkout::class)->timer)->toBe($container->get(Timer::class))
        ->and($container->scope()->get(Profile::class)->user)->toBeInstanceOf(CurrentUser::class)
        ->and($container->with([])->get(Checkout::class))->not->toBe($container->get(Checkout::class))
        ->and(Containers::generated(Containers::failure(fn() => $container->with([])->get(Detonator::class))))->toBeTrue();
})->with([
    'namespaced' => ['PsrComponents\\Container\\Tests\\Generated\\Plans' . bin2hex(random_bytes(6))],
    'with a leading backslash' => ['\\PsrComponents\\Container\\Tests\\Generated\\Plans' . bin2hex(random_bytes(6))],
    'global' => ['ContainerPlans' . bin2hex(random_bytes(6))],
]);

it('loads a plans class without checking who can write its file', function (): void {
    $directory = dirname(Containers::temporary()) . '/open-classes';
    mkdir($directory);
    chmod($directory, 0o777);
    $class = 'PsrComponents\\Container\\Tests\\Generated\\Open' . bin2hex(random_bytes(6));

    try {
        new Container()->writePlans($directory . '/Plans.php', [Timer::class], $class);
        chmod($directory . '/Plans.php', 0o666);
        autoloaded($class, $directory . '/Plans.php');
        $timer = new Container(plansClass: $class)->get(Timer::class);
        $path = Containers::failure(fn() => new Container(plans: $directory . '/Plans.php'));
    } finally {
        unlink($directory . '/Plans.php');
        rmdir($directory);
    }

    expect($timer)->toBeInstanceOf(Timer::class)
        ->and($path)->toBeInstanceOf(PlanFileNotReadable::class);
});

it('rejects a plans class that cannot be loaded or was not written as plans', function (string $class, string $reason): void {
    $failure = Containers::failure(fn() => new Container(plansClass: $class));

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->path)->toBe($class)
        ->and($failure->reason)->toBe($reason);
})->with([
    'missing' => ['App\\MissingPlans', 'no class by that name can be loaded; write it with writePlans() and its class argument into a file the autoloader finds'],
    'not plans' => [Timer::class, 'it is not a class that writePlans() wrote; write it again with writePlans() and its class argument'],
]);

it('rejects both a plan file and a plans class', function (): void {
    $path = Containers::temporary();
    new Container()->writePlans($path, [Timer::class]);
    $failure = Containers::failure(fn() => new Container(plans: $path, plansClass: 'App\\Plans'));

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->path)->toBe($path)
        ->and($failure->reason)->toBe('plansClass names plans as well; pass the plan file or the plans class, not both');
});

it('refuses to write plans under a name that is not a class name', function (string $class): void {
    $path = Containers::temporary();
    $failure = Containers::failure(fn() => new Container()->writePlans($path, [Timer::class], $class));

    expect($failure)->toBeInstanceOf(PlanFileNotWritable::class)
        ->and($failure->path)->toBe($path)
        ->and($failure->reason)->toBe(sprintf('"%s" is not a class name; pass one such as App\\ContainerPlans', $class))
        ->and(is_file($path))->toBeFalse();
})->with(['empty' => [''], 'code' => ['App\\Plans{}echo 1;//'], 'trailing backslash' => ['App\\'], 'digit' => ['App\\1Plans']]);
