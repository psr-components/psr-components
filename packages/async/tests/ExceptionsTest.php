<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ChannelClosed;
use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\FiberLimit;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ScopeClosed;
use PsrComponents\Async\Exceptions\TimedOut;

dataset('exceptions', [
    'Cancelled' => [new Cancelled(), Error::class, [], 'Scope::shield()'],
    'TimedOut' => [new TimedOut(2.5), RuntimeException::class, ['seconds' => 2.5], '2.5'],
    'ChannelClosed sending' => [new ChannelClosed(true), RuntimeException::class, ['sending' => true], 'send'],
    'ChannelClosed receiving' => [new ChannelClosed(false), RuntimeException::class, ['sending' => false], 'receive'],
    'ScopeClosed' => [new ScopeClosed(), LogicException::class, [], 'before Scope::open() returns'],
    'Deadlock' => [new Deadlock(['a.php:3', 'b.php:9']), RuntimeException::class, ['waiting' => ['a.php:3', 'b.php:9']], 'b.php:9'],
    'ForeignSuspension' => [new ForeignSuspension('task.php', 12), LogicException::class, ['taskFile' => 'task.php', 'taskLine' => 12], 'task.php:12'],
    'DescriptorLimit' => [new DescriptorLimit(1024), RuntimeException::class, ['limit' => 1024], 'PHP 8.6'],
    'FiberLimit' => [new FiberLimit(30000), RuntimeException::class, ['fibers' => 30000], 'vm.max_map_count'],
    'InvalidOption' => [new InvalidOption('limit', 'must be positive.'), InvalidArgumentException::class, ['option' => 'limit', 'reason' => 'must be positive.'], 'The limit option must be positive.'],
]);

it('carries its context and says what to do next', function (Throwable $error, string $parent, array $properties, string $phrase): void {
    expect($error)->toBeInstanceOf($parent);

    foreach ($properties as $name => $value) {
        expect($error->{$name})->toBe($value);
    }

    expect($error->getMessage())->toContain($phrase);
})->with('exceptions');

it('names both settings for a Fiber limit, and for a descriptor limit only the PHP version that has none', function (): void {
    expect(new FiberLimit(1)->getMessage())->toContain('vm.max_map_count')->toContain('fiber.stack_size')
        ->and(new DescriptorLimit(1024)->getMessage())
        ->toBe('stream_select cannot watch a descriptor numbered 1024 or higher. Run PHP 8.6 or later, where Io\Poll has no such limit.');
});

it('lets catch (Exception) pass Cancelled', function (): void {
    expect(new Cancelled())->not->toBeInstanceOf(Exception::class);
});

it('names the backends', function (): void {
    expect(array_map(static fn(PsrComponents\Async\Backend $backend): string => $backend->name, PsrComponents\Async\Backend::cases()))->toBe(['Extension', 'Poll', 'Select']);
});
