<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Dns\Events\QuestionAnswered;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Exceptions\SystemUnsupported;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\Internal\Platform;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Resolver;
use PsrComponents\Dns\Source;
use PsrComponents\Dns\Tests\Support\Machine;
use PsrComponents\Dns\Tests\Support\MdnsPeer;
use PsrComponents\Dns\Tests\Support\NameServer;
use PsrComponents\Dns\Tests\Support\Query;
use PsrComponents\Dns\Tests\Support\ResolvedPeer;
use PsrComponents\Dns\Tests\Support\Store;
use PsrComponents\Dns\Type;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\Logged;

function systemAttempt(Closure $call): mixed
{
    try {
        return $call();
    } catch (Throwable $thrown) {
        return match (true) {
            $thrown instanceof LookupTimedOut => [LookupTimedOut::class, $thrown->seconds],
            $thrown instanceof LookupFailed => [LookupFailed::class, count($thrown->tries)],
            $thrown instanceof NameNotFound => [NameNotFound::class, $thrown->name],
            $thrown instanceof InvalidOption => [InvalidOption::class, $thrown->option],
            default => $thrown::class,
        };
    }
}

function systemServer(string $four = '192.0.2.53'): Closure
{
    return static fn(Query $query): string => match ($query->type) {
        1 => $query->reply()->a($four)->bytes(),
        28 => $query->reply()->aaaa('2001:db8::53')->bytes(),
        12 => $query->reply()->record(12, Names::wire('server.example.com'))->bytes(),
        default => $query->reply()->bytes(),
    };
}

function systemMdns(): Closure
{
    return static fn(array $request): array => $request['op'] === 15
        ? [MdnsPeer::code(0), MdnsPeer::reply(72, 0x2, 0, 0, $request['name'] . '.', 1, (string) inet_pton('192.0.2.1'), 60), MdnsPeer::reply(72, 0x2, 0, 0, $request['name'] . '.', 28, (string) inet_pton('2001:db8::1'), 60)]
        : [MdnsPeer::code(0), MdnsPeer::reply(68, 0x2, 0, 0, $request['name'], (int) $request['type'], $request['type'] === 12 ? Names::wire('host.example.com') : (string) inet_pton('192.0.2.1'), 60)];
}

function systemResolved(): Closure
{
    return static fn(string $method, array $parameters): array => match ($method) {
        'io.systemd.Resolve.ResolveHostname' => ['parameters' => ['addresses' => [['ifindex' => 2, 'family' => $parameters['family'], 'address' => array_map(ord(...), str_split((string) inet_pton($parameters['family'] === 2 ? '192.0.2.1' : '2001:db8::1')))]], 'name' => $parameters['name'], 'flags' => 1]],
        'io.systemd.Resolve.ResolveRecord' => ['parameters' => ['rrs' => [['ifindex' => 2, 'raw' => base64_encode(Names::wire($parameters['name']) . pack('nnNn', 1, 1, 60, 4) . inet_pton('192.0.2.1'))]], 'flags' => 1]],
        default => ['parameters' => ['names' => [['ifindex' => 2, 'name' => 'host.example.com']], 'flags' => 1]],
    };
}

/** @return array<string, mixed> */
function systemError(string $error, array $parameters = []): array
{
    return ['error' => $error, 'parameters' => (object) $parameters];
}

function systemPeer(string $family, ?Closure $script = null): Closure
{
    return $family === 'Darwin'
        ? static fn(Closure $body): mixed => MdnsPeer::serve($script ?? systemMdns(), $body)
        : static fn(Closure $body): mixed => ResolvedPeer::serve($script ?? systemResolved(), $body);
}

function systemAsked(MdnsPeer|ResolvedPeer $peer): int
{
    return $peer instanceof MdnsPeer ? count($peer->requests) : count($peer->calls);
}

function systemEnded(MdnsPeer|ResolvedPeer $peer): int
{
    for ($waited = 0; $peer->ended < systemAsked($peer) && $waited < 1_000; ++$waited) {
        Task::sleep(0.001);
    }

    return $peer->ended;
}

/** @return list<string> */
function systemNames(NameServer $server): array
{
    return array_values(array_unique(array_map(static fn(Query $query): string => $query->name, $server->asked)));
}

/** @return list<array<string, mixed>> */
function systemNotices(FakeLogger $logger): array
{
    return array_values(array_map(static fn(Logged $logged): array => $logged->context, array_filter($logger->logged(), static fn(Logged $logged): bool => $logged->level === LogLevel::Notice)));
}

/** @return list<string> */
function systemAddresses(array $records): array
{
    return array_map(static fn(RecordInterface $record): string => $record instanceof A ? $record->address : (string) $record->type, $records);
}

function systemRewrite(string $text, FakeClock $clock): void
{
    file_put_contents(Machine::path('resolv.conf'), $text);
    touch(Machine::path('resolv.conf'), time() + 60);
    $clock->advance(5);
}

it('resolves, queries and names through the service of the platform, asking no name server', function (Closure $run, string $family, int $asked): void {
    $seen = $run(static fn(): array => NameServer::serve(systemServer(), static function (NameServer $server) use ($family): array {
        Platform::$override = Machine::make($family, resolvConf: "nameserver 127.0.0.1\n", port: $server->port);

        return systemPeer($family)(static function (MdnsPeer|ResolvedPeer $peer) use ($server): array {
            $dns = Resolver::system(clock: new FakeClock(), logger: new FakeLogger());

            return [$dns->resolve('example.com'), systemAddresses($dns->query('example.com', Type::A)), $dns->reverse('192.0.2.1'), systemAsked($peer), count($server->asked)];
        });
    }));

    expect($seen)->toBe([['2001:db8::1', '192.0.2.1'], ['192.0.2.1'], ['host.example.com'], $asked, 0]);
})->with(Backends::runners())->with([
    'Darwin with mDNSResponder' => ['Darwin', 3],
    'Linux with systemd-resolved' => ['Linux', 4],
]);

it('resolves, queries and names through the name servers of resolv.conf where the platform has no service to ask', function (Closure $run, string $family): void {
    $seen = $run(static fn(): array => NameServer::serve(systemServer(), static function (NameServer $server) use ($family): array {
        Platform::$override = Machine::make($family, resolvConf: "nameserver 127.0.0.1\n", port: $server->port);
        $dns = Resolver::system(clock: new FakeClock(), logger: new FakeLogger());

        return [$dns->resolve('example.com'), systemAddresses($dns->query('example.org', Type::A)), $dns->reverse('192.0.2.1'), systemNames($server)];
    }));

    expect($seen)->toBe([['2001:db8::53', '192.0.2.53'], ['192.0.2.53'], ['server.example.com'], ['example.com', 'example.org', '1.2.0.192.in-addr.arpa']]);
})->with(Backends::runners())->with([
    'Linux without systemd-resolved' => 'Linux',
    'BSD' => 'BSD',
    'Darwin without mDNSResponder' => 'Darwin',
]);

it('refuses Windows with SystemUnsupported, which says to pass servers', function (): void {
    Platform::$override = Machine::make('Windows');

    expect(static fn(): Resolver => Resolver::system())->toThrow(static function (SystemUnsupported $unsupported): void {
        expect($unsupported->system)->toBe('Windows')->and($unsupported->getMessage())->toContain('servers');
    });
});

it('refuses a serverTimeout or attempts outside their bounds before it looks at the platform', function (Closure $make, string $option): void {
    Platform::$override = Machine::make('Windows');

    expect(systemAttempt($make))->toBe([InvalidOption::class, $option]);
})->with([
    'serverTimeout 0' => [static fn(): Resolver => Resolver::system(serverTimeout: 0), 'serverTimeout'],
    'serverTimeout below 0' => [static fn(): Resolver => Resolver::system(serverTimeout: -1), 'serverTimeout'],
    'serverTimeout over a day' => [static fn(): Resolver => Resolver::system(serverTimeout: 86_400.5), 'serverTimeout'],
    'serverTimeout infinite' => [static fn(): Resolver => Resolver::system(serverTimeout: INF), 'serverTimeout'],
    'serverTimeout not a number' => [static fn(): Resolver => Resolver::system(serverTimeout: NAN), 'serverTimeout'],
    'attempts 0' => [static fn(): Resolver => Resolver::system(attempts: 0), 'attempts'],
]);

it('answers from the name servers of resolv.conf while a service that refuses or answers outside its protocol is left alone for 30 s by the resolver\'s clock, with one notice', function (Closure $run, string $family, Closure $script, string $service): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $logger = new FakeLogger();
    $seen = $run(static fn(): array => NameServer::serve(systemServer(), static function (NameServer $server) use ($family, $script, $clock, $logger): array {
        Platform::$override = Machine::make($family, resolvConf: "nameserver 127.0.0.1\n", port: $server->port);

        return systemPeer($family, $script)(static function (MdnsPeer|ResolvedPeer $peer) use ($server, $clock, $logger): array {
            $dns = Resolver::system(clock: $clock, logger: $logger);
            $first = $dns->resolve('example.com');
            $after = systemAsked($peer);
            $notices = systemNotices($logger);
            $dns->resolve('two.example.com');
            $dns->resolve('three.example.com');
            $during = systemAsked($peer);
            $clock->advance(29);
            $dns->resolve('four.example.com');
            $before = systemAsked($peer);
            $clock->advance(1);
            $dns->resolve('five.example.com');

            return [$first, $after > 0, $during - $after, $before - $after, systemAsked($peer) > $before, systemNames($server), $notices, count(systemNotices($logger))];
        });
    }));

    expect($seen[0])->toBe(['2001:db8::53', '192.0.2.53'])
        ->and(array_slice($seen, 1, 5))->toBe([true, 0, 0, true, ['example.com', 'two.example.com', 'three.example.com', 'four.example.com', 'five.example.com']])
        ->and(array_map(static fn(array $context): array => [$context['service'], $context['seconds'], is_string($context['reason'])], $seen[6]))->toBe([[$service, 30, true]])
        ->and($seen[7])->toBe(2);
})->with(Backends::runners())->with([
    'mDNSResponder refuses the request' => ['Darwin', static fn(array $request): array => [MdnsPeer::code(-65540)], 'mDNSResponder'],
    'systemd-resolved answers what is not JSON' => ['Linux', static fn(string $method, array $parameters): string => "not json\0", 'systemd-resolved'],
]);

it('returns what a service answers with a failure as that answer, asking the service again at the next lookup and no name server', function (Closure $run, string $family, Closure $script, array $failure): void {
    $logger = new FakeLogger();
    $seen = $run(static fn(): array => NameServer::serve(systemServer(), static function (NameServer $server) use ($family, $script, $logger): array {
        Platform::$override = Machine::make($family, resolvConf: "nameserver 127.0.0.1\n", port: $server->port);

        return systemPeer($family, $script)(static function (MdnsPeer|ResolvedPeer $peer) use ($server, $logger): array {
            $dns = Resolver::system(serverTimeout: 0.05, clock: new FakeClock(), logger: $logger);

            return [systemAttempt(static fn(): array => $dns->query('example.com', Type::A)), systemAttempt(static fn(): array => $dns->query('example.com', Type::A)), systemAsked($peer), count($server->asked), systemNotices($logger)];
        });
    }));

    expect($seen)->toBe([$failure, $failure, 2, 0, []]);
})->with(Backends::runners())->with([
    'systemd-resolved: NoNameServers' => ['Linux', static fn(string $method, array $parameters): array => systemError('io.systemd.Resolve.NoNameServers'), [LookupFailed::class, 1]],
    'systemd-resolved: QueryTimedOut, with the serverTimeout of 0.05 s it was handed' => ['Linux', static fn(string $method, array $parameters): array => systemError('io.systemd.Resolve.QueryTimedOut'), [LookupTimedOut::class, 0.05]],
    'systemd-resolved: a malformed record' => ['Linux', static fn(string $method, array $parameters): array => ['parameters' => ['rrs' => [['ifindex' => 2, 'raw' => base64_encode("\x07example")]], 'flags' => 1]], [LookupFailed::class, 1]],
    'mDNSResponder: a malformed record' => ['Darwin', static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(68, 0x2, 0, 0, 'example.com.', 1, "\xC0\x00\x02", 60)], [LookupFailed::class, 1]],
    'mDNSResponder: silence, a timeout of the serverTimeout of 0.05 s asserted as a number' => ['Darwin', static fn(array $request): ?array => null, [LookupTimedOut::class, 0.05]],
    'systemd-resolved: silence, a timeout of the serverTimeout of 0.05 s asserted as a number' => ['Linux', static fn(string $method, array $parameters): ?array => null, [LookupTimedOut::class, 0.05]],
]);

it('sends every query to the name servers of resolv.conf once systemd-resolved has no ResolveRecord, with one notice and no 30 s, while it still resolves and names', function (Closure $run): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $logger = new FakeLogger();
    $seen = $run(static fn(): array => NameServer::serve(systemServer(), static function (NameServer $server) use ($clock, $logger): array {
        Platform::$override = Machine::make('Linux', resolvConf: "nameserver 127.0.0.1\n", port: $server->port);

        return ResolvedPeer::serve(
            static fn(string $method, array $parameters): array => $method === 'io.systemd.Resolve.ResolveRecord' ? systemError('org.varlink.service.MethodNotFound', ['method' => $method]) : systemResolved()($method, $parameters),
            static function (ResolvedPeer $peer) use ($server, $clock, $logger): array {
                $dns = Resolver::system(clock: $clock, logger: $logger);
                $queried = [systemAddresses($dns->query('example.com', Type::A)), systemAddresses($dns->query('two.example.com', Type::A))];
                $clock->advance(30);
                $queried[] = systemAddresses($dns->query('three.example.com', Type::A));

                return [$queried, $dns->resolve('example.com'), $dns->reverse('192.0.2.1'), array_count_values(array_column($peer->calls, 'method')), systemNames($server), systemNotices($logger)];
            },
        );
    }));

    expect(array_slice($seen, 0, 5))->toBe([
        [['192.0.2.53'], ['192.0.2.53'], ['192.0.2.53']],
        ['2001:db8::1', '192.0.2.1'],
        ['host.example.com'],
        ['io.systemd.Resolve.ResolveRecord' => 1, 'io.systemd.Resolve.ResolveHostname' => 2, 'io.systemd.Resolve.ResolveAddress' => 1],
        ['example.com', 'two.example.com', 'three.example.com'],
    ])->and(array_map(static fn(array $context): array => array_keys($context), $seen[5]))->toBe([['service', 'reason']])
        ->and($seen[5][0]['service'])->toBe('systemd-resolved');
})->with(Backends::runners());

it('answers an IP address and refuses a name under onion before any back end, and hands localhost and names under invalid to the service', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(systemServer(), static function (NameServer $server): array {
        Platform::$override = Machine::make('Darwin', resolvConf: "nameserver 127.0.0.1\n", port: $server->port);

        return MdnsPeer::serve(systemMdns(), static function (MdnsPeer $peer) use ($server): array {
            $dns = Resolver::system(clock: new FakeClock());
            $before = [$dns->resolve('192.0.2.7'), systemAttempt(static fn(): array => $dns->resolve('x.onion')), $dns->query('x.onion', Type::A), $peer->requests];
            $dns->resolve('localhost');
            $dns->resolve('x.invalid');

            return [...$before, array_column($peer->requests, 'name'), count($server->asked)];
        });
    }));

    expect($seen)->toBe([['192.0.2.7'], [NameNotFound::class, 'x.onion'], [], [], ['localhost', 'x.invalid'], 0]);
})->with(Backends::runners());

it('caches nothing a service answers and reports its answers as Source::System', function (Closure $run, string $family): void {
    $events = new FakeEventDispatcher();
    $store = new Store();
    $seen = $run(static fn(): array => NameServer::serve(systemServer(), static function (NameServer $server) use ($family, $events, $store): array {
        Platform::$override = Machine::make($family, resolvConf: "nameserver 127.0.0.1\n", port: $server->port);

        return systemPeer($family)(static function (MdnsPeer|ResolvedPeer $peer) use ($events, $store): array {
            $dns = Resolver::system(cache: $store, clock: new FakeClock(), events: $events);
            $dns->query('example.com', Type::A);
            $dns->query('example.com', Type::A);

            return [systemAsked($peer), array_map(static fn(object $event): ?Source => $event instanceof QuestionAnswered ? $event->source : null, $events->dispatched())];
        });
    }));

    expect($seen)->toBe([2, [Source::System, Source::System]])->and($store->writes)->toBe([])->and($store->reads)->toBe([]);
})->with(Backends::runners())->with(['Darwin', 'Linux']);

it('tries a name server as often as resolv.conf says, or as the attempts argument says', function (Closure $run, ?int $attempts, int $tries): void {
    $seen = $run(static fn(): mixed => NameServer::serve(static fn(Query $query): string => $query->reply()->rcode(2)->bytes(), static function (NameServer $server) use ($attempts): mixed {
        Platform::$override = Machine::make('BSD', resolvConf: "nameserver 127.0.0.1\noptions timeout:3 attempts:4\n", port: $server->port);

        return systemAttempt(static fn(): array => Resolver::system(attempts: $attempts, clock: new FakeClock())->query('example.com', Type::A));
    }));

    expect($seen)->toBe([LookupFailed::class, $tries]);
})->with(Backends::runners())->with([
    'attempts:4 in resolv.conf' => [null, 4],
    'attempts: 1' => [1, 1],
]);

it('gives a silent name server the serverTimeout argument, here 0.05 s with one attempt, asserted as the number the timeout carries', function (Closure $run): void {
    $seen = $run(static fn(): mixed => NameServer::serve(static fn(Query $query): ?string => null, static function (NameServer $server): mixed {
        Platform::$override = Machine::make('BSD', resolvConf: "nameserver 127.0.0.1\noptions timeout:3 attempts:4\n", port: $server->port);

        return systemAttempt(static fn(): array => Resolver::system(serverTimeout: 0.05, attempts: 1, clock: new FakeClock(), logger: new FakeLogger())->query('example.com', Type::A));
    }));

    expect($seen)->toBe([LookupTimedOut::class, 0.05]);
})->with(Backends::runners());

it('hands systemd-resolved the serverTimeout of resolv.conf, of the argument over it, and of resolv.conf rewritten, read from the timeout it answers at once', function (Closure $run, float|int|null $serverTimeout, array $seconds): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $seen = $run(static function () use ($serverTimeout, $clock): array {
        Platform::$override = Machine::make('Linux', resolvConf: "nameserver 127.0.0.1\noptions timeout:3 attempts:4\n");

        return ResolvedPeer::serve(static fn(string $method, array $parameters): array => systemError('io.systemd.Resolve.QueryTimedOut'), static function (ResolvedPeer $peer) use ($serverTimeout, $clock): array {
            $dns = Resolver::system(serverTimeout: $serverTimeout, clock: $clock);
            $before = systemAttempt(static fn(): array => $dns->query('example.com', Type::A));
            systemRewrite("nameserver 127.0.0.1\noptions timeout:7 attempts:4\n", $clock);

            return [$before, systemAttempt(static fn(): array => $dns->query('example.com', Type::A))];
        });
    });

    expect($seen)->toBe([[LookupTimedOut::class, $seconds[0]], [LookupTimedOut::class, $seconds[1]]]);
})->with(Backends::runners())->with([
    'resolv.conf' => [null, [3.0, 7.0]],
    'serverTimeout: 0.05' => [0.05, [0.05, 0.05]],
]);

it('hands mDNSResponder the serverTimeout of resolv.conf, here its smallest, 1 s, waited for once and asserted as the number the timeout carries', function (Closure $run): void {
    $seen = $run(static function (): mixed {
        Platform::$override = Machine::make('Darwin', resolvConf: "nameserver 127.0.0.1\noptions timeout:1\n");

        return MdnsPeer::serve(static fn(array $request): ?array => null, static fn(MdnsPeer $peer): mixed => systemAttempt(static fn(): array => Resolver::system(clock: new FakeClock())->query('example.com', Type::A)));
    });

    expect($seen)->toBe([LookupTimedOut::class, 1.0]);
})->with(array_slice(Backends::runners(), 0, 1));

it('sends a lookup after resolv.conf is rewritten to the new server, asking it again for a name the old one answered', function (Closure $run): void {
    $probe = @stream_socket_server('tcp://[::1]:0');

    if ($probe === false) {
        $this->markTestSkipped('cannot listen on ::1');
    }

    fclose($probe);
    $clock = new FakeClock('2027-01-01 00:00:00');
    $seen = $run(static function () use ($clock): array {
        [$oldListener, $newListener] = NameServer::reserveAll(['127.0.0.1', '::1']);

        return NameServer::serve(systemServer('192.0.2.1'), static fn(NameServer $old): array => NameServer::serve(systemServer('192.0.2.2'), static function (NameServer $new) use ($old, $clock): array {
            Platform::$override = Machine::make('BSD', resolvConf: "nameserver 127.0.0.1\n", port: $old->port);
            $dns = Resolver::system(clock: $clock);
            $first = $dns->query('example.com', Type::A);
            systemRewrite("nameserver ::1\n", $clock);
            $second = $dns->query('example.com', Type::A);

            return [systemAddresses($first), systemAddresses($second), count($old->asked), systemNames($new)];
        }, '::1', listener: $newListener), listener: $oldListener);
    });

    expect($seen)->toBe([['192.0.2.1'], ['192.0.2.2'], 1, ['example.com']]);
})->with(Backends::runners());

it('ends a lookup in flight at the service or at the name servers behind it with ResolverClosed once another task closes, and every lookup after', function (Closure $run, Closure $script, bool $behind): void {
    $seen = $run(static function () use ($script, $behind): array {
        $arrived = new Condition();

        return NameServer::serve(static function (Query $query) use ($arrived): ?string {
            $arrived->wakeAll();

            return null;
        }, static function (NameServer $server) use ($arrived, $script, $behind): array {
            Platform::$override = Machine::make('Darwin', resolvConf: "nameserver 127.0.0.1\n", port: $server->port);

            return MdnsPeer::serve(static function (array $request) use ($arrived, $script): ?array {
                $arrived->wakeAll();

                return $script($request);
            }, static fn(MdnsPeer $peer): array => Scope::open(static function (Scope $scope) use ($server, $peer, $arrived, $behind): array {
                $dns = Resolver::system(serverTimeout: 60, clock: new FakeClock());
                $task = $scope->spawn(static fn(): mixed => systemAttempt(static fn(): array => $dns->resolve('example.com')));

                while (($behind ? $server->asked : $peer->requests) === []) {
                    $arrived->wait();
                }

                $dns->close();

                return [$task->await(), systemAttempt(static fn(): array => $dns->resolve('example.com')), count($peer->requests), $behind ? count($server->asked) > 0 : count($server->asked)];
            }));
        });
    });

    expect($seen)->toBe([ResolverClosed::class, ResolverClosed::class, 1, $behind ? true : 0]);
})->with(Backends::runners())->with([
    'at the service' => [static fn(array $request): ?array => null, false],
    'at the name servers behind it' => [static fn(array $request): array => [MdnsPeer::code(-65540)], true],
]);

it('returns IPv4 50 ms after it through each service while IPv6 stays silent, and ends the pending request', function (Closure $run, string $family, Closure $script): void {
    [$result, $elapsed, $ended, $asked] = $run(static function () use ($family, $script): array {
        Platform::$override = Machine::make($family, resolvConf: "nameserver 127.0.0.1\n");

        return systemPeer($family, $script)(static function (MdnsPeer|ResolvedPeer $peer): array {
            $dns = Resolver::system(serverTimeout: 5, clock: new FakeClock());
            $began = hrtime(true);
            $result = $dns->resolve('example.com');
            $elapsed = (hrtime(true) - $began) / 1_000_000_000;

            return [$result, $elapsed, systemEnded($peer), systemAsked($peer)];
        });
    });

    expect($result)->toBe(['192.0.2.1'])
        ->and($elapsed)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(0.5)
        ->and($ended)->toBeGreaterThanOrEqual(1)->toBe($asked);
})->with(Backends::runners())->with([
    'mDNSResponder' => ['Darwin', static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(72, 0x2, 0, 0, $request['name'] . '.', 1, (string) inet_pton('192.0.2.1'), 60)]],
    'systemd-resolved' => ['Linux', static fn(string $method, array $parameters): ?array => $parameters['family'] === 2 ? systemResolved()($method, $parameters) : null],
]);
