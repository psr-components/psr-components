<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Exceptions\SystemUnsupported;
use PsrComponents\Dns\NameNotFoundExceptionInterface;
use PsrComponents\Dns\ResolverExceptionInterface;

$tries = [['server' => '192.0.2.53:53', 'outcome' => 'server failure']];

it('carries what happened and says what to do next', function (ResolverExceptionInterface $exception, array $context, string $says): void {
    expect(get_object_vars($exception))->toBe($context)->and($exception->getMessage())->toContain($says);
})->with([
    'NameNotFound' => [new NameNotFound('nothing.example'), ['name' => 'nothing.example'], 'nothing.example'],
    'LookupFailed' => [new LookupFailed('example.com', 15, $tries), ['name' => 'example.com', 'type' => 15, 'tries' => $tries], '192.0.2.53:53: server failure'],
    'LookupTimedOut' => [new LookupTimedOut('example.com', 15, 5.0, [['server' => '192.0.2.53:53', 'outcome' => 'no reply']]), ['name' => 'example.com', 'type' => 15, 'seconds' => 5.0, 'tries' => [['server' => '192.0.2.53:53', 'outcome' => 'no reply']]], '192.0.2.53:53: no reply'],
    'InvalidName' => [new InvalidName("bad\x00name", 'has a label longer than 63 characters'), ['name' => "bad\x00name", 'reason' => 'has a label longer than 63 characters'], 'bad\000name'],
    'InvalidOption' => [new InvalidOption('servers', 'must name at least one server'), ['option' => 'servers', 'reason' => 'must name at least one server'], 'servers'],
    'SystemUnsupported' => [new SystemUnsupported('Windows'), ['system' => 'Windows'], 'servers'],
    'ResolverClosed' => [new ResolverClosed(), [], 'closed'],
]);

it('is a name-not-found exception only for NameNotFound', function (): void {
    expect(new NameNotFound('a.example'))->toBeInstanceOf(NameNotFoundExceptionInterface::class)
        ->and(new LookupFailed('a.example', 1, []))->not->toBeInstanceOf(NameNotFoundExceptionInterface::class);
});

it('makes a sentence of an empty list of tries', function (): void {
    expect(new LookupFailed('a.example', 1, [])->getMessage())->toContain('no server was tried')
        ->and(new LookupTimedOut('a.example', 999, 1.5, [])->getMessage())->toContain('no server was tried')->toContain('type 999')->toContain('1.5 seconds');
});

it('names a known type in the message', function (): void {
    expect(new LookupFailed('a.example', 28, [])->getMessage())->toContain('type Aaaa');
});

it('builds its messages when a test runs, not only when a dataset is read', function (): void {
    expect(new InvalidName('a b', 'has a space')->getMessage())->toContain('a b')
        ->and(new InvalidOption('ndots', 'must be positive')->getMessage())->toContain('ndots')
        ->and(new SystemUnsupported('Windows')->getMessage())->toContain('Windows')
        ->and(new ResolverClosed()->getMessage())->toContain('closed');
});
