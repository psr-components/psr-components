<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Exceptions\SystemUnsupported;
use PsrComponents\Dns\Internal\Mdns;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Internal\Trace;
use PsrComponents\Dns\Internal\Unusable;
use PsrComponents\Dns\NameNotFoundExceptionInterface;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Resolver;
use PsrComponents\Dns\ResolverExceptionInterface;
use PsrComponents\Dns\Testing\FakeResolver;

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

it('shows the text a caller or a peer gave with its control and format characters escaped, in every message', function (Closure $thrown, string $raw, string $shown): void {
    $message = '';

    try {
        $thrown();
    } catch (Throwable $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toContain($shown)->not->toContain($raw);
})->with([
    'InvalidName of a name with a right-to-left override and NEL' => [static fn(): array => new Resolver(servers: ['192.0.2.53'], hosts: false)->resolve("\u{202e}\u{85}bad"), "\u{202e}\u{85}bad", '\342\200\256\302\205bad'],
    'InvalidName of a name outside ASCII with a line separator' => [static fn(): array => new Resolver(servers: ['192.0.2.53'], hosts: false)->resolve("bü\u{2028}cher.example"), "bü\u{2028}cher", 'bü\342\200\250cher.example'],
    'NameNotFound of a name with a line separator' => [static fn(): never => throw new NameNotFound("a\u{2028}b"), "a\u{2028}b", 'a\342\200\250b'],
    'LookupFailed of a name and a server with a line feed' => [static fn(): never => throw new LookupFailed("a\u{202e}b", 1, [['server' => "/tmp/m\ndns", 'outcome' => 'no reply']]), "/tmp/m\ndns", 'a\342\200\256b (type A): /tmp/m\ndns: no reply'],
    'LookupTimedOut of a name and a server with a line feed' => [static fn(): never => throw new LookupTimedOut("a\u{202e}b", 1, 5.0, [['server' => "/tmp/m\ndns", 'outcome' => 'no reply']]), "/tmp/m\ndns", 'a\342\200\256b (type A) within 5 seconds: /tmp/m\ndns: no reply'],
    'InvalidOption of an address a record builder is given' => [static fn(): A => A::of('example.com', "1.2.3.4\n[2026-12-29] CRITICAL forged"), "\n[2026", '1.2.3.4\n[2026-12-29] CRITICAL forged'],
    'InvalidOption of a server with a carriage return and a line feed' => [static fn(): Resolver => new Resolver(servers: ["1.1.1.1\r\nforged"]), "\r\n", '1.1.1.1\r\nforged'],
    'InvalidOption of a server with a scheme and a byte that is not UTF-8' => [static fn(): Resolver => new Resolver(servers: ["https://\xff"]), "\xff", 'https://\377'],
    'InvalidOption of an address to reverse' => [static fn(): array => new Resolver(servers: ['192.0.2.53'], hosts: false)->reverse("\u{202e}192.0.2.1"), "\u{202e}", '\342\200\256192.0.2.1'],
    'the fake resolver\'s assertion on a name with a right-to-left override' => [static fn() => new FakeResolver()->assertResolved("a\u{202e}b"), "\u{202e}", 'a\342\200\256b'],
    'the fake resolver\'s refusal of an address with a line feed' => [static fn() => new FakeResolver()->returns('example.com', ["1.2.3.4\nforged"]), "\nforged", '1.2.3.4\nforged'],
    'the socket of a system service at a path with a line feed' => [static function (): void {
        try {
            new Mdns(sys_get_temp_dir() . "/missing\nmdns.sock", static fn(): float => 5.0, new Reports())->addresses('example.com', new Trace());
        } catch (Unusable $unusable) {
            throw new RuntimeException($unusable->reason);
        }
    }, "\nmdns", 'missing\nmdns.sock'],
]);
