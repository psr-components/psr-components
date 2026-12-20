<?php

declare(strict_types=1);

use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\PlanFileNotReadable;
use PsrComponents\Container\Exceptions\PlanFileNotWritable;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Internal\PlanFile;
use PsrComponents\Container\Tests\Fixtures\Checkout;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CycleA;
use PsrComponents\Container\Tests\Fixtures\Defaulted;
use PsrComponents\Container\Tests\Fixtures\FileLogger;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\Suspending;
use PsrComponents\Container\Tests\Fixtures\Timer;

it('writes a plan file and reports what it planned', function (): void {
    $path = Containers::temporary();
    $report = new Container()->writePlans($path, [Checkout::class]);
    $plans = require $path;

    expect($report->planned)->toBe(array_keys($plans))
        ->and($plans)->toHaveKey(Checkout::class);
});

it('resolves from the plan file', function (): void {
    $path = Containers::temporary();
    new Container()->writePlans($path, [Checkout::class]);
    $plans = require $path;
    $plans[Checkout::class][2][0][1] = null;
    file_put_contents($path, '<?php return ' . var_export($plans, true) . ';');
    opcache_invalidate($path, true);

    $failure = Containers::failure(fn() => new Container(plans: $path)->get(Checkout::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([Checkout::class, PsrComponents\Container\Tests\Fixtures\PaymentGateway::class . ' $gateway'])
        ->and(new Container()->get(Checkout::class))->toBeInstanceOf(Checkout::class);
});

it('falls back to reflection for a class missing from the plan', function (): void {
    $path = Containers::temporary();
    new Container()->writePlans($path, [Timer::class]);

    expect(new Container(plans: $path)->get(Checkout::class))->toBeInstanceOf(Checkout::class);
});

it('keeps object defaults out of the file', function (): void {
    $path = Containers::temporary();
    new Container()->writePlans($path, [Defaulted::class]);
    $source = (string) file_get_contents($path);

    expect(new Container(plans: $path)->get(Defaulted::class)->logger)->toBeInstanceOf(FileLogger::class)
        ->and($source)->not->toContain('__set_state')
        ->and($source)->not->toContain('FileLogger');
});

it('writes atomically over an existing file', function (): void {
    $path = Containers::temporary();
    $container = new Container();
    $container->writePlans($path, [Timer::class]);
    $container->writePlans($path, [Checkout::class]);

    expect(require $path)->toHaveKey(Checkout::class)
        ->and(array_filter(scandir(dirname($path)) ?: [], static fn(string $file): bool => str_starts_with($file, '.plans')))->toBe([]);
});

it('fails to write into a missing directory', function (): void {
    $path = dirname(Containers::temporary()) . '/missing/plans.php';
    $failure = Containers::failure(fn() => new Container()->writePlans($path, [Timer::class]));

    expect($failure)->toBeInstanceOf(PlanFileNotWritable::class)
        ->and($failure->path)->toBe($path);
});

it('fails to write into a read-only directory', function (): void {
    $directory = dirname(Containers::temporary()) . '/locked';
    mkdir($directory, 0o555);

    try {
        $failure = Containers::failure(fn() => new Container()->writePlans($directory . '/plans.php', [Timer::class]));
    } finally {
        chmod($directory, 0o755);
        rmdir($directory);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotWritable::class)
        ->and($failure->path)->toBe($directory . '/plans.php');
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root can write into a read-only directory');

it('rejects a plan file that is not valid PHP', function (): void {
    $path = dirname(Containers::temporary()) . '/broken-plans.php';
    file_put_contents($path, '<?php return [');

    try {
        $failure = Containers::failure(fn() => new Container(plans: $path));
    } finally {
        unlink($path);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toContain('not valid PHP');
});

it('leaves nothing behind when the file cannot be put in place', function (): void {
    $directory = dirname(Containers::temporary()) . '/occupied';
    mkdir($directory . '/plans.php', 0o755, true);
    touch($directory . '/plans.php/keep');

    try {
        $failure = Containers::failure(fn() => new Container()->writePlans($directory . '/plans.php', [Timer::class]));
        $left = array_values(array_filter(scandir($directory) ?: [], static fn(string $file): bool => str_starts_with($file, '.plans')));
    } finally {
        unlink($directory . '/plans.php/keep');
        rmdir($directory . '/plans.php');
        array_map(unlink(...), glob($directory . '/.plans-*') ?: []);
        rmdir($directory);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotWritable::class)
        ->and($left)->toBe([]);
});

it('rejects a missing or malformed plan file', function (): void {
    $malformed = Containers::temporary();
    file_put_contents($malformed, '<?php return 42;');

    $missing = Containers::failure(fn() => new Container(plans: '/nowhere/plans.php'));
    $wrong = Containers::failure(fn() => new Container(plans: $malformed));

    expect($missing)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($missing->path)->toBe('/nowhere/plans.php')
        ->and($wrong)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($wrong->reason)->toContain('array');
});

it('plans every fixture class for the planned test containers', function (): void {
    $plans = PlanFile::read(Containers::plans());

    expect($plans)->toHaveKey(CycleA::class)
        ->and($plans)->toHaveKey(Suspending::class)
        ->and($plans)->not->toHaveKey(LoggerContract::class);
});
