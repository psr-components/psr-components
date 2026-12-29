<?php

declare(strict_types=1);

use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Dns\Events\QuestionAnswered;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Internal\Client;
use PsrComponents\Dns\Internal\Config;
use PsrComponents\Dns\Internal\Hosts;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\Internal\Outcome;
use PsrComponents\Dns\Internal\Questions;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Internal\Stub;
use PsrComponents\Dns\Internal\Trace;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Ptr;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;
use PsrComponents\Dns\Tests\Support\NameServer;
use PsrComponents\Dns\Tests\Support\Query;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

/** @param list<string> $search */
function stubTo(string $server, array $search = [], int $ndots = 1, ?string $hosts = null, ?Reports $reports = null): Stub
{
    $config = Config::of([$server], $search, $ndots, 5, 1, false);
    $reports ??= new Reports();
    $parsed = $hosts === null ? null : Hosts::parse($hosts);
    $settings = static fn(): Config => $config;

    return new Stub($settings, $parsed === null ? null : static fn(): Hosts => $parsed, new Questions(new Client($settings, new SystemClock(), $reports), $reports), $reports);
}

/** @return array{string, int, ?Source, ?bool, list<string>} */
function stubSeen(Outcome $outcome): array
{
    return [$outcome->name, $outcome->type, $outcome->source, $outcome->exists, array_map(static fn(RecordInterface $record): string => match (true) {
        $record instanceof A, $record instanceof Aaaa => $record->address,
        $record instanceof Ptr => $record->host,
        default => $record->data,
    }, $outcome->records)];
}

/** @return list<array{string, int}> */
function stubAsked(NameServer $server): array
{
    return array_map(static fn(Query $query): array => [$query->name, $query->type], $server->asked);
}

it('answers localhost and every name under it with the loopback addresses by rule, in the letter case given, without asking or reporting', function (Closure $run, string $name): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(), static function (NameServer $server) use ($name, $events): array {
        $stub = stubTo($server->server, ['corp.example'], hosts: '192.0.2.9 localhost', reports: new Reports(events: $events));
        $trimmed = rtrim($name, '.');

        return [
            array_map(stubSeen(...), $stub->addresses($name, new Trace())),
            [stubSeen($stub->records($trimmed, 1, new Trace())), stubSeen($stub->records($trimmed, 28, new Trace())), stubSeen($stub->records($trimmed, 15, new Trace()))],
            count($server->asked),
        ];
    }));
    $bare = rtrim($name, '.');

    expect($seen)->toBe([
        [[$bare, 1, null, true, ['127.0.0.1']], [$bare, 28, null, true, ['::1']]],
        [[$bare, 1, null, true, ['127.0.0.1']], [$bare, 28, null, true, ['::1']], [$bare, 15, null, true, []]],
        0,
    ])->and($events->dispatched())->toBe([]);
})->with(Backends::runners())->with(['localhost', 'LocalHost', 'a.b.localhost', 'localhost.', 'x.LOCALHOST.']);

it('answers invalid and every name under it with nothing, as a name that does not exist, without asking or reporting', function (Closure $run, string $name): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(), static function (NameServer $server) use ($name, $events): array {
        $stub = stubTo($server->server, ['corp.example'], reports: new Reports(events: $events));

        return [array_map(stubSeen(...), $stub->addresses($name, new Trace())), stubSeen($stub->records(rtrim($name, '.'), 1, new Trace())), count($server->asked)];
    }));
    $bare = rtrim($name, '.');

    expect($seen)->toBe([[[$bare, 1, null, false, []], [$bare, 28, null, false, []]], [$bare, 1, null, false, []], 0])
        ->and($events->dispatched())->toBe([]);
})->with(Backends::runners())->with(['invalid', 'x.invalid', 'x.Invalid.']);

it('gives the addresses the hosts file lists for a name by family, with its zone, as answers from the hosts file it reports', function (Closure $run, string $name): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(), static function (NameServer $server) use ($name, $events): array {
        $stub = stubTo($server->server, ['corp.example'], hosts: "192.0.2.10 db\nfe80::10%lo0 db\n192.0.2.11 db\n192.0.2.12 v4only\n", reports: new Reports(events: $events));

        return [array_map(stubSeen(...), $stub->addresses($name, new Trace())), array_map(stubSeen(...), $stub->addresses('v4only', new Trace())), count($server->asked)];
    }));

    expect($seen)->toBe([
        [['db', 1, Source::Hosts, true, ['192.0.2.10', '192.0.2.11']], ['db', 28, Source::Hosts, true, ['fe80::10%lo0']]],
        [['v4only', 1, Source::Hosts, true, ['192.0.2.12']], ['v4only', 28, Source::Hosts, true, []]],
        0,
    ])->and(array_map(static fn(object $event): array => $event instanceof QuestionAnswered ? [$event->name, $event->type, $event->source] : [], $events->dispatched()))
        ->toBe([['db', 1, Source::Hosts], ['db', 28, Source::Hosts], ['v4only', 1, Source::Hosts], ['v4only', 28, Source::Hosts]]);
})->with(Backends::runners())->with(['db', 'db.']);

it('ends the search list with the outcomes of the last candidate when none has records or a failure', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->rcode(3)->bytes(), static function (NameServer $server): array {
        $outcomes = stubTo($server->server, ['corp.example', 'example.net'])->addresses('db', new Trace());

        return [array_map(stubSeen(...), $outcomes), array_values(array_unique(array_map(static fn(Query $query): string => $query->name, $server->asked)))];
    }));

    expect($seen)->toBe([[['db', 1, Source::Server, false, []], ['db', 28, Source::Server, false, []]], ['db.corp.example', 'db.example.net', 'db']]);
})->with(Backends::runners());

it('tries a name with at least ndots dots as it is first and a name with fewer under each suffix first', function (Closure $run, string $name, int $ndots, array $asked): void {
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->rcode(3)->bytes(), static function (NameServer $server) use ($name, $ndots): array {
        stubTo($server->server, ['corp.example'], $ndots)->addresses($name, new Trace());

        return array_values(array_unique(array_map(static fn(Query $query): string => $query->name, $server->asked)));
    }));

    expect($seen)->toBe($asked);
})->with(Backends::runners())->with([
    'one dot, ndots 1' => ['a.b', 1, ['a.b', 'a.b.corp.example']],
    'one dot, ndots 2' => ['a.b', 2, ['a.b.corp.example', 'a.b']],
    'no dot, ndots 0' => ['a', 0, ['a', 'a.corp.example']],
    'a trailing dot' => ['a.b.', 2, ['a.b']],
]);

it('leaves out a candidate the suffix would make longer than 253 characters', function (Closure $run): void {
    $long = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 50)]);
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->rcode(3)->bytes(), static function (NameServer $server) use ($long): array {
        stubTo($server->server, ['corp.example', 'x'])->addresses($long, new Trace());

        return array_values(array_unique(array_map(static fn(Query $query): string => $query->name, $server->asked)));
    }));

    expect($seen)->toBe([$long, $long . '.x']);
})->with(Backends::runners());

it('asks for a name as given with no hosts file and no search list in records()', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(), static function (NameServer $server): array {
        $outcome = stubTo($server->server, ['corp.example'], hosts: '192.0.2.10 db')->records('db', 1, new Trace());

        return [stubSeen($outcome), stubAsked($server)];
    }));

    expect($seen)->toBe([['db', 1, Source::Server, true, ['192.0.2.1']], [['db', 1]]]);
})->with(Backends::runners());

it('names an address from the hosts file, leaving out a name the hosts file gives that is no DNS name, and reports it', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->rcode(3)->bytes(), static function (NameServer $server) use ($events): array {
        $outcome = stubTo($server->server, hosts: "192.0.2.10 db bad..name db.example\n", reports: new Reports(events: $events))->names('192.0.2.10', new Trace());

        return [stubSeen($outcome), count($server->asked)];
    }));

    expect($seen)->toBe([['10.2.0.192.in-addr.arpa', 12, Source::Hosts, true, ['db', 'db.example']], 0])
        ->and($events->dispatched())->toHaveCount(1);
})->with(Backends::runners());

it('asks a PTR question for an address the hosts file does not name, or names only with what is no DNS name', function (Closure $run, ?string $hosts): void {
    $seen = $run(static fn(): array => NameServer::serve(static fn(Query $query): string => $query->reply()->record(12, Names::wire('host.example.com'))->bytes(), static function (NameServer $server) use ($hosts): array {
        $outcome = stubTo($server->server, hosts: $hosts)->names('2001:db8::1', new Trace());

        return [stubSeen($outcome), stubAsked($server)];
    }));
    $arpa = '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';

    expect($seen)->toBe([[$arpa, 12, Source::Server, true, ['host.example.com']], [[$arpa, 12]]]);
})->with(Backends::runners())->with(['no hosts file' => [null], 'another address listed' => ["192.0.2.10 db\n"], 'only a bad name' => ["2001:db8::1 bad..name\n"]]);

it('closes its questions', function (Closure $run): void {
    $seen = $run(static fn(): string => NameServer::serve(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(), static function (NameServer $server): string {
        $stub = stubTo($server->server);
        $stub->close();

        try {
            $stub->records('example.com', 1, new Trace());
        } catch (ResolverClosed $closed) {
            return $closed::class;
        }

        return 'answered';
    }));

    expect($seen)->toBe(ResolverClosed::class);
})->with(Backends::runners());
