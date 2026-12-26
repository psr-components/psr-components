<?php

declare(strict_types=1);

use PsrComponents\Async\Backend;
use PsrComponents\Async\Internal\Drivers;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Internal\SelectDriver;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\ProbeDriver;
use PsrComponents\Clock\Testing\FakeClock;

it('picks the backend from the PHP version and the platform', function (int $version, string $family, Backend $backend): void {
    expect(Drivers::detect($version, $family))->toBe($backend);
})->with([
    [80500, 'Linux', Backend::Select],
    [80600, 'Linux', Backend::Poll],
    [80600, 'Darwin', Backend::Poll],
    [80600, 'Windows', Backend::Select],
    [80700, 'BSD', Backend::Poll],
]);

it('makes the driver for a backend', function (): void {
    expect(Drivers::make(Backend::Poll))->toBeInstanceOf(PollDriver::class)
        ->and(Drivers::make(Backend::Select))->toBeInstanceOf(SelectDriver::class)
        ->and(Drivers::make(Backend::Extension))->toBeInstanceOf(SelectDriver::class);
});

it('reports the backend it runs on', function (): void {
    $runtime = new Runtime();
    $loop = new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime);

    expect($runtime->backend)->toBe(Drivers::detect())
        ->and($loop)->toBeInstanceOf(Loop::class)
        ->and($loop instanceof Loop ? $loop->backend : null)->toBe($runtime->backend);
});

it('builds the driver of its backend whenever it needs one, also after dropping the one it was given', function (Backend $backend, string $class): void {
    $probe = new ProbeDriver();
    $loop = new Loop(new FakeClock('2026-01-01 00:00:00'), null, 100_000_000, $probe, $backend);
    $driver = new ReflectionProperty(Loop::class, 'driver');
    [$a, $b] = Pairs::sockets();
    $loop->run(static function () use ($probe): void {
        $probe->watching = 1;
    });
    $dropped = $driver->getValue($loop);
    fwrite($b, 'x');
    $loop->run(static function () use ($loop, $a): void {
        $loop->ready($a, false);
    });

    expect($dropped)->toBeNull()->and($driver->getValue($loop))->toBeInstanceOf($class);
})->with([
    'on poll' => [Backend::Poll, PollDriver::class],
    'on select' => [Backend::Select, SelectDriver::class],
]);
