<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Testing\AssertionFailed;
use PsrComponents\Container\Testing\FakeContainer;
use PsrComponents\Container\Testing\InvalidExpectation;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\Timer;

it('records every get in order', function (): void {
    $container = new FakeContainer(['a' => 1, Timer::class => new Timer()]);
    $container->get('a');
    $container->get(Timer::class);
    $container->has('a');
    $failure = Containers::failure(fn() => $container->get('missing'));

    expect($container->resolved())->toBe(['a', Timer::class, 'missing'])
        ->and($failure)->toBeInstanceOf(NotFound::class)
        ->and($failure->getMessage())->toContain("new FakeContainer(['missing' => ...])");

    $container->reset();

    expect($container->resolved())->toBe([]);
});

it('passes each assertion', function (): void {
    $container = new FakeContainer(['a' => 1]);
    $container->assertNothingResolved();
    $container->assertNotResolved('a');
    $container->assertResolved('a', 0);
    $container->get('a');
    $container->get('a');
    $container->assertResolved('a');
    $container->assertResolved('a', 2);
    $container->assertNotResolved('b');

    expect($container->resolved())->toBe(['a', 'a']);
});

it('fails each assertion with what it resolved', function (Closure $assert, string $message): void {
    $container = new FakeContainer(['a' => 1, "b\n" => 2]);
    $container->get('a');
    $container->get("b\n");

    expect(static fn() => $assert($container))->toThrow(AssertionFailed::class, $message);
})->with([
    'resolved' => [static fn(FakeContainer $c) => $c->assertResolved('c'), 'Expected "c" to be resolved. Resolved: a, b\\n.'],
    'times' => [static fn(FakeContainer $c) => $c->assertResolved('a', 2), 'Expected "a" to be resolved 2 times, but it was resolved 1 time. Resolved: a, b\\n.'],
    'not resolved' => [static fn(FakeContainer $c) => $c->assertNotResolved('a'), 'Expected "a" not to be resolved, but it was resolved 1 time. Resolved: a, b\\n.'],
    'nothing' => [static fn(FakeContainer $c) => $c->assertNothingResolved(), 'Expected nothing to be resolved. Resolved: a, b\\n.'],
]);

it('says when nothing was resolved', function (): void {
    expect(static fn() => new FakeContainer()->assertResolved('a'))->toThrow(AssertionFailed::class, 'Expected "a" to be resolved. Nothing was resolved.');
});

it('rejects a negative count', function (): void {
    expect(static fn() => new FakeContainer()->assertResolved('a', -1))->toThrow(InvalidExpectation::class, 'The expected number of times must be zero or greater; got -1.');

    try {
        new FakeContainer()->assertResolved('a', -1);
    } catch (InvalidExpectation $exception) {
        expect($exception->expectation)->toBe('times');

        return;
    }

    throw new RuntimeException('InvalidExpectation was not thrown.');
});

it('counts passing assertions toward PHPUnit', function (): void {
    $container = new FakeContainer();
    $before = Assert::getCount();
    $container->assertNothingResolved();
    $container->assertNotResolved('a');
    $container->assertResolved('a', 0);

    expect(Assert::getCount())->toBe($before + 3);
});

it('quotes an ID with control characters as a PHP literal in its advice', function (): void {
    $failure = Containers::failure(fn() => new FakeContainer()->get("a\nb\"\$c"));

    expect($failure->getMessage())->not->toContain("\n")
        ->and($failure->getMessage())->toContain('new FakeContainer(["a\\x0Ab\\"\\$c" => ...])');
});
