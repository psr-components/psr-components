<?php

declare(strict_types=1);

use PsrComponents\Container\Exceptions\ScopeViolation;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CurrentUser;
use PsrComponents\Container\Tests\Fixtures\FileLogger;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\Reporter;
use PsrComponents\Container\Tests\Fixtures\Timer;

it('overrides definitions without touching the original', function (Closure $make): void {
    $container = $make([LoggerContract::class => FileLogger::class]);
    $timer = $container->get(Timer::class);
    $fixed = new Timer();
    $other = $container->with([Timer::class => $fixed]);

    expect($other->get(Timer::class))->toBe($fixed)
        ->and($container->get(Timer::class))->toBe($timer)
        ->and($other->get(LoggerContract::class))->toBeInstanceOf(FileLogger::class)
        ->and($other->get(LoggerContract::class))->not->toBe($container->get(LoggerContract::class))
        ->and($other->get(Reporter::class)->logger)->toBe($other->get(LoggerContract::class));
})->with(Containers::modes());

it('warns when a new container is discarded', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $container = new PsrComponents\Container\Container();
        $container->with([]);
        $container->scope();
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBe([
        'The return value of method PsrComponents\Container\Container::with() should either be used or intentionally ignored by casting it as (void)',
        'The return value of method PsrComponents\Container\Container::scope() should either be used or intentionally ignored by casting it as (void)',
    ]);
});

it('returns a root from a scope', function (Closure $make): void {
    $root = $make()->scope()->with([]);

    expect(Containers::failure(fn() => $root->get(CurrentUser::class)))->toBeInstanceOf(ScopeViolation::class)
        ->and($root->scope()->get(CurrentUser::class))->toBeInstanceOf(CurrentUser::class);
})->with(Containers::modes());
