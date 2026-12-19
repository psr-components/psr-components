<?php

declare(strict_types=1);

use Psr\Container\NotFoundExceptionInterface;
use PsrComponents\Container\Container;
use PsrComponents\Http\Handlers\Exceptions\InvalidMiddleware;
use PsrComponents\Http\Handlers\Pipeline;
use PsrComponents\Http\Handlers\Tests\Fixtures\AddHeader;
use PsrComponents\Http\Handlers\Tests\Fixtures\Greets;
use PsrComponents\Http\Handlers\Tests\Fixtures\Messages;
use PsrComponents\Http\Handlers\Tests\Fixtures\RecordingContainer;
use PsrComponents\Http\Handlers\Tests\Fixtures\ShortCircuit;

it('resolves a string entry only when a request reaches it', function (): void {
    $container = new RecordingContainer(['short' => new ShortCircuit(), 'add' => new AddHeader('lazy')]);
    $guarded = new Pipeline(['short', 'add'], Messages::echo(), $container);

    expect($container->calls)->toBe([]);

    $guarded->handle(Messages::request());
    expect($container->calls)->toBe(['short']);

    $container->calls = [];
    $open = new Pipeline(['add'], Messages::echo(), $container);
    $open->handle(Messages::request());
    $open->handle(Messages::request());

    expect($container->calls)->toBe(['add', 'add']);
});

it('resolves through psr-components/container', function (): void {
    $response = new Pipeline([Greets::class], Messages::echo(), new Container())->handle(Messages::request());

    expect($response->getHeaderLine('X-Greeting'))->toBe('hello 0');
});

it('passes container exceptions through and retries on the next request', function (): void {
    $container = new RecordingContainer(['add' => new AddHeader('a')]);
    $failure = new RuntimeException('database down');
    $container->failures['add'] = $failure;
    $pipeline = new Pipeline(['add'], Messages::echo(), $container);

    expect(failure(fn() => $pipeline->handle(Messages::request())))->toBe($failure);

    unset($container->failures['add']);

    expect($pipeline->handle(Messages::request())->getHeaderLine('X-Added'))->toBe('a')
        ->and($container->calls)->toBe(['add', 'add']);
});

it('passes a not-found exception through unchanged', function (): void {
    $failure = failure(fn() => new Pipeline(['App\\Missing'], Messages::echo(), new Container())->handle(Messages::request()));

    expect($failure)->toBeInstanceOf(NotFoundExceptionInterface::class);
});

it('rejects a resolved entry that is not middleware', function (): void {
    $pipeline = new Pipeline([new AddHeader('a'), 'clock'], Messages::echo(), new RecordingContainer(['clock' => new stdClass()]));
    $failure = failure(fn() => $pipeline->handle(Messages::request()));

    expect($failure)->toBeInstanceOf(InvalidMiddleware::class)
        ->and($failure->position)->toBe(1)
        ->and($failure->entry)->toBe('clock')
        ->and($failure->getMessage())->toContain('stdClass');
});
