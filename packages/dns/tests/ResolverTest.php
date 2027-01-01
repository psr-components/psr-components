<?php

declare(strict_types=1);

use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Paths;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Dns\Events\QuestionAnswered;
use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\Internal\Order;
use PsrComponents\Dns\Internal\Platform;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Ptr;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Resolver;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Dns\Source;
use PsrComponents\Dns\Tests\Support\Machine;
use PsrComponents\Dns\Tests\Support\NameServer;
use PsrComponents\Dns\Tests\Support\Query;
use PsrComponents\Dns\Tests\Support\Store;
use PsrComponents\Dns\Type;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

function resolverAttempt(Closure $call): mixed
{
    try {
        return $call();
    } catch (Throwable $thrown) {
        return $thrown;
    }
}

/** @return list<string> */
function resolverNames(NameServer $server): array
{
    return array_values(array_unique(array_map(static fn(Query $query): string => $query->name, $server->asked)));
}

/** @return list<array{string, int}> */
function resolverQuestions(NameServer $server): array
{
    return array_map(static fn(Query $query): array => [$query->name, $query->type], $server->asked);
}

function resolverSeen(mixed $value): mixed
{
    return match (true) {
        $value instanceof NameNotFound => [NameNotFound::class, $value->name],
        $value instanceof InvalidOption => [InvalidOption::class, $value->option],
        $value instanceof Throwable => $value::class,
        default => $value,
    };
}

/** @return list<?bool> */
function resolverExists(FakeEventDispatcher $events): array
{
    return array_map(static fn(object $event): ?bool => $event instanceof QuestionAnswered ? $event->exists : null, $events->dispatched());
}

function resolverDelayed(NameServer $server, ?FakeEventDispatcher $events = null): Resolver
{
    return new Resolver(servers: [$server->server], serverTimeout: 5, attempts: 1, hosts: false, events: $events);
}

/** @return array{mixed, float} */
function resolverTimed(Closure $call): array
{
    $began = hrtime(true);
    $result = $call();

    return [$result, (hrtime(true) - $began) / 1_000_000_000];
}

function resolverLate(Scope $scope, string $bytes): Closure
{
    return static function (Udp $udp, string $from) use ($scope, $bytes): void {
        $scope->spawn(static function () use ($udp, $from, $bytes): void {
            Task::sleep(0.5);
            $udp->send($bytes, $from);
        });
    };
}

it('implements the candidate interface', function (): void {
    expect(new Resolver(servers: ['192.0.2.53'], hosts: false))->toBeInstanceOf(ResolverInterface::class);
});

it('walks the search list in the design\'s order', function (Closure $run, string $name, array $asked, array $result): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === 'db.example.net' && $query->type === 1 ? $query->reply()->a('192.0.2.7')->bytes() : $query->reply()->rcode(3)->bytes(),
        static function (NameServer $server) use ($name): array {
            $dns = new Resolver(servers: [$server->server], search: ['corp.example', 'example.net'], hosts: false);
            $outcome = resolverAttempt(static fn(): array => $dns->resolve($name));

            return [resolverNames($server), resolverSeen($outcome)];
        },
    ));

    expect($seen)->toBe([$asked, $result]);
})->with(Backends::runners())->with([
    'fewer dots than ndots: the suffixes first' => ['db', ['db.corp.example', 'db.example.net'], ['192.0.2.7']],
    'as many dots as ndots: itself first, then under each suffix' => ['db.internal', ['db.internal', 'db.internal.corp.example', 'db.internal.example.net'], [NameNotFound::class, 'db.internal']],
    'a trailing dot: nothing else' => ['db.', ['db'], [NameNotFound::class, 'db']],
]);

it('ends the search list at a candidate that fails, and returns the addresses of the family that answered', function (Closure $run, Closure $first, mixed $result, array $asked): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === 'db.corp.example' ? $first($query) : $query->reply()->a('192.0.2.7')->bytes(),
        static function (NameServer $server): array {
            $dns = new Resolver(servers: [$server->server], search: ['corp.example', 'example.net'], hosts: false);
            $outcome = resolverAttempt(static fn(): array => $dns->resolve('db'));

            return [resolverSeen($outcome), resolverNames($server)];
        },
    ));

    expect($seen)->toBe([$result, $asked]);
})->with(Backends::runners())->with([
    'code 2 for both families' => [static fn(Query $query): string => $query->reply()->rcode(2)->bytes(), LookupFailed::class, ['db.corp.example']],
    'A answered and AAAA code 2' => [static fn(Query $query): string => $query->type === 1 ? $query->reply()->a('192.0.2.8')->bytes() : $query->reply()->rcode(2)->bytes(), ['192.0.2.8'], ['db.corp.example']],
    'A code 3 and AAAA code 2' => [static fn(Query $query): string => $query->reply()->rcode($query->type === 1 ? 3 : 2)->bytes(), LookupFailed::class, ['db.corp.example']],
    'A code 2 and AAAA code 3' => [static fn(Query $query): string => $query->reply()->rcode($query->type === 1 ? 2 : 3)->bytes(), LookupFailed::class, ['db.corp.example']],
    'A answered and AAAA code 3' => [static fn(Query $query): string => $query->type === 1 ? $query->reply()->a('192.0.2.8')->bytes() : $query->reply()->rcode(3)->bytes(), ['192.0.2.8'], ['db.corp.example']],
]);

it('returns the addresses of both families each once, in the order RFC 6724 gives them, the families interleaved', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->type === 1 ? $query->reply()->a('192.0.2.1')->a('192.0.2.2')->a('192.0.2.1')->bytes() : $query->reply()->aaaa('2001:db8::1')->aaaa('2001:DB8::1')->bytes(),
        static fn(NameServer $server): array => new Resolver(servers: [$server->server], hosts: false)->resolve('example.com'),
    ));

    expect($seen)->toBe(['2001:db8::1', '192.0.2.1', '192.0.2.2']);
})->with(Backends::runners());

it('orders the addresses resolve() returns by their sources, an address with no source last', function (Closure $run, ?string $source, array $result): void {
    Order::$source = static fn(string $destination): ?string => $destination === '2001:db8::1' ? $source : $destination;
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->type === 1 ? $query->reply()->a('192.0.2.1')->bytes() : $query->reply()->aaaa('2001:db8::1')->bytes(),
        static fn(NameServer $server): array => new Resolver(servers: [$server->server], hosts: false)->resolve('example.com'),
    ));

    expect($seen)->toBe($result);
})->with(Backends::runners())->with([
    'each address its own source' => ['2001:db8::1', ['2001:db8::1', '192.0.2.1']],
    'no source for the IPv6 address' => [null, ['192.0.2.1', '2001:db8::1']],
]);

it('takes the first 64 addresses of each family an answer gives, orders only those, probes none again within 5 s, and still returns every record from query()', function (Closure $run): void {
    $four = array_map(static fn(int $at): string => (string) long2ip(0x0A000000 + $at), range(1, 1_000));
    $six = array_map(static fn(int $at): string => '2001:db8::' . dechex($at), range(1, 1_000));
    $probes = new ArrayObject();
    Order::$source = static function (string $destination) use ($probes): string {
        $probes->append($destination);

        return $destination;
    };
    $seen = $run(static fn(): array => NameServer::serve(
        static function (Query $query) use ($four, $six): string {
            if ($query->transport === 'udp') {
                return $query->reply()->truncated()->bytes();
            }

            $reply = $query->reply();

            foreach ($query->type === 1 ? $four : $six as $address) {
                $query->type === 1 ? $reply->a($address) : $reply->aaaa($address);
            }

            return $reply->bytes();
        },
        static function (NameServer $server) use ($probes): array {
            $dns = new Resolver(servers: [$server->server], hosts: false, clock: new FakeClock('2027-01-01 00:00:00'));
            $first = $dns->resolve('flood.example');
            $probed = count($probes);
            $second = $dns->resolve('flood.example');

            return [$first, $second, $probed, count($probes) - $probed, count($dns->query('flood.example', Type::A)), count($dns->query('flood.example', Type::Aaaa))];
        },
    ));
    $expected = [];

    foreach (range(0, 63) as $at) {
        $expected[] = $six[$at];
        $expected[] = $four[$at];
    }

    expect($seen)->toBe([$expected, $expected, 128, 0, 1_000, 1_000]);
})->with(Backends::runners());

it('asks one question for a name written with and without its trailing dot', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->type === 1 ? $query->reply()->a('192.0.2.1')->bytes() : $query->reply()->aaaa('2001:db8::1')->bytes(),
        static function (NameServer $server): array {
            $dns = new Resolver(servers: [$server->server], hosts: false);

            return [$dns->resolve('example.com.'), $dns->resolve('Example.com'), count($dns->query('example.com.', Type::A)), resolverQuestions($server)];
        },
    ));

    expect($seen)->toBe([['2001:db8::1', '192.0.2.1'], ['2001:db8::1', '192.0.2.1'], 1, [['example.com', 1], ['example.com', 28]]]);
})->with(Backends::runners());

it('returns the IPv4 addresses alone 50 ms after a positive IPv4 answer while IPv6 stays silent, well inside a serverTimeout of 5 s', function (Closure $run): void {
    [$result, $elapsed] = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => $query->type === 1 ? $query->reply()->a('192.0.2.1')->bytes() : null,
        static fn(NameServer $server): array => resolverTimed(static fn(): array => resolverDelayed($server)->resolve('example.com')),
    ));

    expect($result)->toBe(['192.0.2.1'])->and($elapsed)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(0.5);
})->with(Backends::runners());

it('returns both families when IPv6 answers right after IPv4, inside the 50 ms', function (Closure $run): void {
    $result = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->type === 1 ? $query->reply()->a('192.0.2.1')->bytes() : $query->reply()->aaaa('2001:db8::1')->bytes(),
        static fn(NameServer $server): array => resolverDelayed($server)->resolve('example.com'),
    ));

    expect($result)->toBe(['2001:db8::1', '192.0.2.1']);
})->with(Backends::runners());

it('waits as long as IPv6 takes, here 0.5 s, when IPv4 answers with no address or fails', function (Closure $run, Closure $four): void {
    [$result, $elapsed] = $run(static fn(): array => Scope::open(static fn(Scope $scope): array => NameServer::serve(
        static fn(Query $query): string|Closure => $query->type === 1 ? $four($query) : resolverLate($scope, $query->reply()->aaaa('2001:db8::1')->bytes()),
        static fn(NameServer $server): array => resolverTimed(static fn(): array => resolverDelayed($server)->resolve('example.com')),
    )));

    expect($result)->toBe(['2001:db8::1'])->and($elapsed)->toBeGreaterThanOrEqual(0.5);
})->with(Backends::runners())->with([
    'no address' => [static fn(Query $query): string => $query->reply()->bytes()],
    'a failure' => [static fn(Query $query): string => $query->reply()->rcode(2)->bytes()],
]);

it('waits for IPv4, here 0.5 s, when IPv6 answers first', function (Closure $run): void {
    [$result, $elapsed] = $run(static fn(): array => Scope::open(static fn(Scope $scope): array => NameServer::serve(
        static fn(Query $query): string|Closure => $query->type === 1 ? resolverLate($scope, $query->reply()->a('192.0.2.1')->bytes()) : $query->reply()->aaaa('2001:db8::1')->bytes(),
        static fn(NameServer $server): array => resolverTimed(static fn(): array => resolverDelayed($server)->resolve('example.com')),
    )));

    expect($result)->toBe(['2001:db8::1', '192.0.2.1'])->and($elapsed)->toBeGreaterThanOrEqual(0.5);
})->with(Backends::runners());

it('serves IPv4 from its cache and asks IPv6 again at the next resolve() of a name whose IPv6 it let go', function (Closure $run): void {
    [$first, $second, $questions] = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => $query->type === 1 ? $query->reply()->a('192.0.2.1')->bytes() : null,
        static function (NameServer $server): array {
            $dns = resolverDelayed($server);

            return [$dns->resolve('example.com'), $dns->resolve('example.com'), resolverQuestions($server)];
        },
    ));

    expect($first)->toBe(['192.0.2.1'])
        ->and($second)->toBe(['192.0.2.1'])
        ->and($questions)->toBe([['example.com', 1], ['example.com', 28], ['example.com', 28]]);
})->with(Backends::runners());

it('leaves no question running once resolve() has returned IPv4 alone: the run ends within 0.5 s of a serverTimeout of 5 s and no event follows', function (Closure $run, int $callers): void {
    $events = new FakeEventDispatcher();
    [[$results, $atReturn], $elapsed] = resolverTimed(static fn(): array => $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => $query->type === 1 ? $query->reply()->a('192.0.2.1')->bytes() : null,
        static function (NameServer $server) use ($events, $callers): array {
            $dns = resolverDelayed($server, $events);
            $results = Scope::all(array_fill(0, $callers, static fn(): array => $dns->resolve('example.com')));

            return [$results, count($events->dispatched())];
        },
    )));
    $eventsAfterReturn = array_slice($events->dispatched(), $atReturn);

    expect($results)->toBe(array_fill(0, $callers, ['192.0.2.1']))->and($elapsed)->toBeLessThan(0.5)->and($eventsAfterReturn)->toBe([]);
})->with(Backends::runners())->with([
    'one resolve()' => 1,
    'two resolve() of the name at once, the second sharing both questions of the first' => 2,
]);

it('keeps answering a query() for AAAA that shares the question resolve() let go, the AAAA answer 0.5 s late', function (Closure $run, bool $resolveFirst): void {
    ['resolved' => $resolved, 'queried' => $queried] = $run(static fn(): array => Scope::open(static fn(Scope $scope): array => NameServer::serve(
        static fn(Query $query): string|Closure => $query->type === 1 ? $query->reply()->a('192.0.2.1')->bytes() : resolverLate($scope, $query->reply()->aaaa('2001:db8::1')->bytes()),
        static function (NameServer $server) use ($resolveFirst): array {
            $dns = resolverDelayed($server);
            $resolve = static fn(): array => $dns->resolve('example.com');
            $query = static fn(): array => $dns->query('example.com', Type::Aaaa);

            return Scope::all($resolveFirst ? ['resolved' => $resolve, 'queried' => $query] : ['queried' => $query, 'resolved' => $resolve]);
        },
    )));

    expect($resolved)->toBe(['192.0.2.1'])->and(array_map(static fn(RecordInterface $record): string => $record instanceof Aaaa ? $record->address : '', $queried))->toBe(['2001:db8::1']);
})->with(Backends::runners())->with([
    'resolve() asks first, so query() leads the question once resolve() lets it go' => true,
    'query() asks first and leads the question throughout' => false,
]);

it('answers the special names and IP addresses without asking a server or dispatching an event', function (Closure $run, Closure $call, mixed $result): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server) use ($call, $events): array {
            $dns = new Resolver(servers: [$server->server], search: ['corp.example'], hosts: false, events: $events);

            return [resolverSeen(resolverAttempt(static fn(): mixed => $call($dns))), count($server->asked)];
        },
    ));

    expect($seen)->toBe([$result, 0])->and($events->dispatched())->toBe([]);
})->with(Backends::runners())->with([
    'localhost' => [static fn(Resolver $dns): array => array_diff(['127.0.0.1', '::1'], $dns->resolve('localhost')), []],
    'a name under localhost' => [static fn(Resolver $dns): int => count(array_intersect(['127.0.0.1', '::1'], $dns->resolve('a.b.localhost'))), 2],
    'a name under invalid' => [static fn(Resolver $dns): array => $dns->resolve('x.invalid'), [NameNotFound::class, 'x.invalid']],
    'a name under onion' => [static fn(Resolver $dns): array => $dns->resolve('x.onion'), [NameNotFound::class, 'x.onion']],
    'onion itself, in capitals' => [static fn(Resolver $dns): array => $dns->resolve('ONION.'), [NameNotFound::class, 'ONION']],
    'a query under onion' => [static fn(Resolver $dns): array => $dns->query('x.onion', Type::A), []],
    'a query under invalid' => [static fn(Resolver $dns): array => $dns->query('x.invalid', Type::A), []],
    'a query for the address of localhost' => [static fn(Resolver $dns): array => array_map(static fn(RecordInterface $record): array => [$record::class, $record instanceof A ? $record->address : null], $dns->query('localhost', Type::A)), [[A::class, '127.0.0.1']]],
    'a query for another type of localhost' => [static fn(Resolver $dns): array => $dns->query('localhost', Type::Mx), []],
    'an IPv4 address' => [static fn(Resolver $dns): array => $dns->resolve('192.0.2.7'), ['192.0.2.7']],
    'an IPv6 address' => [static fn(Resolver $dns): array => $dns->resolve('2001:db8::7'), ['2001:db8::7']],
    'an IPv6 address with a zone' => [static fn(Resolver $dns): array => $dns->resolve('fe80::1%en0'), ['fe80::1%en0']],
]);

it('answers from the hosts file of the machine before asking a server, and asks the server with hosts: false', function (Closure $run): void {
    Platform::$override = Machine::make(hosts: "192.0.2.10 db\n2001:db8::10 db\n");
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->type === 1 ? $query->reply()->a('192.0.2.99')->bytes() : $query->reply()->rcode(3)->bytes(),
        static function (NameServer $server) use ($events): array {
            $listed = new Resolver(servers: [$server->server], events: $events)->resolve('db');
            $named = new Resolver(servers: [$server->server])->reverse('192.0.2.10');
            $before = count($server->asked);

            return [$listed, $named, $before, new Resolver(servers: [$server->server], hosts: false)->resolve('db'), resolverNames($server)];
        },
    ));

    expect($seen)->toBe([['2001:db8::10', '192.0.2.10'], ['db'], 0, ['192.0.2.99'], ['db']])
        ->and(array_map(static fn(object $event): ?Source => $event instanceof QuestionAnswered ? $event->source : null, $events->dispatched()))->toBe([Source::Hosts, Source::Hosts]);
})->with(Backends::runners());

it('reads no hosts file when it is made with hosts: true, and reads it at the first lookup', function (Closure $run): void {
    Platform::$override = Machine::make(hosts: "192.0.2.10 db\n");
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(3)->bytes(),
        static function (NameServer $server): array {
            $dns = new Resolver(servers: [$server->server]);
            file_put_contents(Machine::path('hosts'), "192.0.2.11 db\n");

            return [$dns->resolve('db'), count($server->asked)];
        },
    ));

    expect($seen)->toBe([['192.0.2.11'], 0]);
})->with(Backends::runners());

it('asks query() for the name as given whatever the search list, with a type as a case or a number alike', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->type === 1 ? $query->reply()->rcode(3)->bytes() : $query->reply()->bytes(),
        static function (NameServer $server) use ($events): array {
            $dns = new Resolver(servers: [$server->server], search: ['corp.example'], hosts: false, events: $events);

            return [$dns->query('db', Type::A), $dns->query('db', Type::Mx), $dns->query('db.', 15), resolverQuestions($server)];
        },
    ));

    expect($seen)->toBe([[], [], [], [['db', 1], ['db', 15], ['db', 15]]])->and(resolverExists($events))->toBe([false, true, true]);
})->with(Backends::runners());

it('refuses a type outside 0 to 65535 before anything is asked', function (int $type): void {
    $events = new FakeEventDispatcher();

    expect(resolverSeen(resolverAttempt(static fn(): array => new Resolver(servers: ['192.0.2.53'], hosts: false, events: $events)->query('example.com', $type))))->toBe([InvalidOption::class, 'type'])
        ->and($events->dispatched())->toBe([]);
})->with([-1, 65_536]);

it('names an address by a PTR question under in-addr.arpa or ip6.arpa', function (Closure $run, string $address, mixed $result, array $asked): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === '3.2.0.192.in-addr.arpa' ? $query->reply()->rcode(3)->bytes() : $query->reply()->record(12, Names::wire('host.example.com'))->bytes(),
        static function (NameServer $server) use ($address): array {
            $dns = new Resolver(servers: [$server->server], hosts: false);

            return [resolverSeen(resolverAttempt(static fn(): array => $dns->reverse($address))), resolverQuestions($server)];
        },
    ));

    expect($seen)->toBe([$result, $asked]);
})->with(Backends::runners())->with([
    'IPv4' => ['192.0.2.1', ['host.example.com'], [['1.2.0.192.in-addr.arpa', 12]]],
    'IPv6' => ['2001:db8::1', ['host.example.com'], [['1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa', 12]]],
    'code 3' => ['192.0.2.3', [NameNotFound::class, '192.0.2.3'], [['3.2.0.192.in-addr.arpa', 12]]],
    'not an address' => ['not-an-address', [InvalidOption::class, 'address'], []],
]);

it('throws a failure reverse() is handed', function (Closure $run): void {
    $seen = $run(static fn(): mixed => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(2)->bytes(),
        static fn(NameServer $server): mixed => resolverSeen(resolverAttempt(static fn(): array => new Resolver(servers: [$server->server], hosts: false)->reverse('192.0.2.1'))),
    ));

    expect($seen)->toBe(LookupFailed::class);
})->with(Backends::runners());

it('throws a failure query() is handed', function (Closure $run): void {
    $seen = $run(static fn(): mixed => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(5)->bytes(),
        static fn(NameServer $server): mixed => resolverSeen(resolverAttempt(static fn(): array => new Resolver(servers: [$server->server], hosts: false)->query('example.com', Type::Txt))),
    ));

    expect($seen)->toBe(LookupFailed::class);
})->with(Backends::runners());

it('turns a call timeout of 0.05 s against a silent server given 5 s, a hundred times apart, into LookupTimedOut with every try cut off', function (Closure $run, Closure $call, string $name, int $type): void {
    $seen = $run(static fn(): mixed => NameServer::serve(
        static fn(Query $query): ?string => null,
        static function (NameServer $server) use ($call): mixed {
            $dns = new Resolver(servers: [$server->server], serverTimeout: 5, hosts: false);

            return resolverAttempt(static fn(): mixed => $call($dns));
        },
    ));

    expect($seen)->toBeInstanceOf(LookupTimedOut::class);
    expect([$seen->name, $seen->type, $seen->seconds])->toBe([$name, $type, 0.05])
        ->and($seen->tries)->not->toBe([])
        ->and(array_unique(array_column($seen->tries, 'outcome')))->toBe(['cut off']);
})->with(Backends::runners())->with([
    'resolve()' => [static fn(Resolver $dns): array => $dns->resolve('example.com', timeout: 0.05), 'example.com', 1],
    'query()' => [static fn(Resolver $dns): array => $dns->query('example.com', Type::Mx, timeout: 0.05), 'example.com', 15],
    'reverse()' => [static fn(Resolver $dns): array => $dns->reverse('192.0.2.1', timeout: 0.05), '192.0.2.1', 12],
]);

it('returns what arrives within the call timeout', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static fn(NameServer $server): array => array_map(static fn(RecordInterface $record): string => $record->data, new Resolver(servers: [$server->server], hosts: false)->query('example.com', Type::A, timeout: 5)),
    ));

    expect($seen)->toBe(["\xc0\x00\x02\x01"]);
})->with(Backends::runners());

it('lets the TimedOut of a 0.05 s scope the caller opened around a lookup against a silent server given 5 s pass through', function (Closure $run): void {
    $seen = $run(static fn(): mixed => NameServer::serve(
        static fn(Query $query): ?string => null,
        static function (NameServer $server): mixed {
            $dns = new Resolver(servers: [$server->server], serverTimeout: 5, hosts: false);

            return resolverAttempt(static fn(): array => Scope::open(static fn(): array => $dns->resolve('example.com', timeout: 60), timeout: 0.05));
        },
    ));

    expect($seen)->toBeInstanceOf(TimedOut::class);
    expect($seen->seconds)->toBe(0.05);
})->with(Backends::runners());

it('lets a TimedOut that the caller\'s own listener throws leave the lookup as it is', function (Closure $run): void {
    $events = new class implements EventDispatcherInterface {
        public function dispatch(object $event): object
        {
            Scope::open(static function (): void {
                Task::sleep(1);
            }, timeout: 0.01);

            return $event;
        }
    };
    $seen = $run(static fn(): mixed => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static fn(NameServer $server): mixed => resolverAttempt(static fn(): array => new Resolver(servers: [$server->server], hosts: false, events: $events)->query('example.com', Type::A, timeout: 60)),
    ));

    expect($seen)->toBeInstanceOf(TimedOut::class);
    expect($seen->seconds)->toBe(0.01);
})->with(Backends::runners());

it('lets Cancelled reach a task cancelled while it looks up', function (Closure $run): void {
    $seen = $run(static fn(): string => NameServer::serve(
        static fn(Query $query): ?string => null,
        static function (NameServer $server): string {
            $dns = new Resolver(servers: [$server->server], hosts: false);

            return Scope::open(static function (Scope $scope) use ($dns, $server): string {
                $task = $scope->spawn(static fn(): array => $dns->resolve('example.com'));

                while ($server->asked === []) {
                    Task::sleep(0.001);
                }

                $task->cancel();

                try {
                    $task->await();
                } catch (Cancelled $cancelled) {
                    return $cancelled::class;
                }

                return 'answered';
            });
        },
    ));

    expect($seen)->toBe(Cancelled::class);
})->with(Backends::runners());

it('refuses a call timeout that is not a finite number of seconds above 0 and at most 86400 before anything is asked', function (Closure $call): void {
    $events = new FakeEventDispatcher();
    $dns = new Resolver(servers: ['192.0.2.53'], hosts: false, events: $events);
    $seen = resolverAttempt(static fn(): mixed => $call($dns));

    expect(resolverSeen($seen))->toBe([InvalidOption::class, 'timeout'])
        ->and($seen instanceof Throwable ? $seen->getMessage() : '')->toContain('above 0 and at most 86400')
        ->and($events->dispatched())->toBe([]);
})->with([
    'resolve() with 0' => [static fn(Resolver $dns): array => $dns->resolve('192.0.2.7', timeout: 0)],
    'resolve() below 0' => [static fn(Resolver $dns): array => $dns->resolve('example.com', timeout: -1)],
    'query() with infinity' => [static fn(Resolver $dns): array => $dns->query('example.com', 1, timeout: INF)],
    'query() with NAN' => [static fn(Resolver $dns): array => $dns->query('example.com', 1, timeout: NAN)],
    'reverse() above a day' => [static fn(Resolver $dns): array => $dns->reverse('192.0.2.1', timeout: 86_400.5)],
]);

it('refuses from the constructor what Config refuses', function (array $arguments, string $option): void {
    expect(resolverSeen(resolverAttempt(static fn(): Resolver => new Resolver(...$arguments))))->toBe([InvalidOption::class, $option]);
})->with([
    'no server' => [['servers' => []], 'servers'],
    'a server that is a name' => [['servers' => ['ns.example.com']], 'servers'],
    'a server that is not a string' => [['servers' => [53]], 'servers'],
    'a search entry that is no name' => [['servers' => ['192.0.2.53'], 'search' => ['a..b']], 'search'],
    'ndots above 15' => [['servers' => ['192.0.2.53'], 'ndots' => 16], 'ndots'],
    'a serverTimeout of 0' => [['servers' => ['192.0.2.53'], 'serverTimeout' => 0], 'serverTimeout'],
    'attempts below 1' => [['servers' => ['192.0.2.53'], 'attempts' => 0], 'attempts'],
]);

it('tells an empty server list to name a server or use Resolver::system()', function (): void {
    $seen = resolverAttempt(static fn(): Resolver => new Resolver(servers: []));

    expect($seen)->toBeInstanceOf(InvalidOption::class)
        ->and($seen->getMessage())->toContain('give at least one server, or use Resolver::system() for the machine\'s own')
        ->and($seen->getMessage())->not->toContain('leave it out');
});

it('refuses a name that cannot be a DNS name before anything is asked', function (Closure $run, Closure $call): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static fn(NameServer $server): array => [resolverSeen(resolverAttempt(static fn(): mixed => $call(new Resolver(servers: [$server->server], hosts: false)))), count($server->asked)],
    ));

    expect($seen)->toBe([InvalidName::class, 0]);
})->with(Backends::runners())->with([
    'resolve()' => [static fn(Resolver $dns): array => $dns->resolve('a..b')],
    'query() with a case' => [static fn(Resolver $dns): array => $dns->query('bad name', Type::A)],
    'query() with a number' => [static fn(Resolver $dns): array => $dns->query(str_repeat('a', 64) . '.example', 1)],
]);

it('throws ResolverClosed from every call once closed, closed twice or once, before checking its arguments', function (Closure $call): void {
    $dns = new Resolver(servers: ['192.0.2.53'], hosts: false);
    $dns->close();
    $dns->close();

    expect(resolverSeen(resolverAttempt(static fn(): mixed => $call($dns))))->toBe(ResolverClosed::class);
})->with([
    'resolve()' => [static fn(Resolver $dns): array => $dns->resolve('example.com')],
    'resolve() of an address' => [static fn(Resolver $dns): array => $dns->resolve('192.0.2.7')],
    'resolve() with a timeout of 0' => [static fn(Resolver $dns): array => $dns->resolve('example.com', timeout: 0)],
    'query()' => [static fn(Resolver $dns): array => $dns->query('example.com', Type::A)],
    'reverse()' => [static fn(Resolver $dns): array => $dns->reverse('192.0.2.1')],
]);

it('throws ResolverClosed from a lookup waiting on a silent server when another task closes the resolver', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => null,
        static function (NameServer $server): array {
            $dns = new Resolver(servers: [$server->server], hosts: false);

            return Scope::open(static function (Scope $scope) use ($dns, $server): array {
                $tasks = [
                    $scope->spawn(static fn(): mixed => resolverSeen(resolverAttempt(static fn(): array => $dns->resolve('example.com')))),
                    $scope->spawn(static fn(): mixed => resolverSeen(resolverAttempt(static fn(): array => $dns->query('example.net', Type::Txt, timeout: 60)))),
                ];

                while (count($server->asked) < 3) {
                    Task::sleep(0.001);
                }

                $dns->close();

                return array_map(static fn(Task $task): mixed => $task->await(), $tasks);
            });
        },
    ));

    expect($seen)->toBe([ResolverClosed::class, ResolverClosed::class]);
})->with(Backends::runners());

it('returns the canonical text of an address and takes what a strict reader refuses as a name', function (Closure $run, string $name, mixed $result, array $asked): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(3)->bytes(),
        static function (NameServer $server) use ($name): array {
            $dns = new Resolver(servers: [$server->server], hosts: false);

            return [resolverSeen(resolverAttempt(static fn(): array => $dns->resolve($name))), resolverNames($server)];
        },
    ));

    expect($seen)->toBe([$result, $asked]);
})->with(Backends::runners())->with([
    'a NUL byte and a name after an address: InvalidName' => ["127.0.0.1\0.evil.example", InvalidName::class, []],
    'v6 in capitals' => ['2001:DB8::7', ['2001:db8::7'], []],
    'v4 inside v6 in capitals' => ['::FFFF:192.0.2.1', ['::ffff:192.0.2.1'], []],
    'v6 with leading zeros in its groups' => ['2001:0db8::0007', ['2001:db8::7'], []],
    'v6 with a zone' => ['fe80::1%en0', ['fe80::1%en0'], []],
    'a zone with a slash: InvalidName' => ['fe80::1%en0/1', InvalidName::class, []],
    'a zone of 33 characters: InvalidName' => ['fe80::1%' . str_repeat('z', 33), InvalidName::class, []],
    'a leading zero: asked as a name' => ['01.2.3.4', [NameNotFound::class, '01.2.3.4'], ['01.2.3.4']],
]);

it('returns from reverse() only the hosts that are host names, in the order received and each once, and query() every PTR record', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === '1.2.0.192.in-addr.arpa'
            ? $query->reply()->record(12, Names::wire('bad host.example'))->record(12, Names::wire('host.example.com'))->record(12, Names::wire('a\\.b.example'))->record(12, Names::wire('Other.example'))->record(12, Names::wire('host.example.com'))->bytes()
            : $query->reply()->record(12, Names::wire('bad host.example'))->record(12, Names::wire('a\\.b.example'))->bytes(),
        static function (NameServer $server): array {
            $dns = new Resolver(servers: [$server->server], hosts: false);

            return [
                $dns->reverse('192.0.2.1'),
                resolverSeen(resolverAttempt(static fn(): array => $dns->reverse('192.0.2.2'))),
                array_map(static fn(RecordInterface $record): string => $record instanceof Ptr ? $record->host : '', $dns->query('1.2.0.192.in-addr.arpa', Type::Ptr)),
            ];
        },
    ));

    expect($seen)->toBe([
        ['host.example.com', 'Other.example'],
        [NameNotFound::class, '192.0.2.2'],
        ['bad\\032host.example', 'host.example.com', 'a\\.b.example', 'Other.example', 'host.example.com'],
    ]);
})->with(Backends::runners());

it('reads no answer from a shared cache that a resolver with other servers wrote', function (Closure $run): void {
    $store = new Store();
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static fn(NameServer $first): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.2')->bytes(),
            static function (NameServer $second) use ($first, $store): array {
                $records = static fn(Resolver $dns): array => array_map(static fn(RecordInterface $record): string => $record instanceof A ? $record->address : '', $dns->query('example.com', Type::A));

                return [
                    $records(new Resolver(servers: [$first->server], hosts: false, cache: $store)),
                    $records(new Resolver(servers: [$second->server], hosts: false, cache: $store)),
                    $records(new Resolver(servers: [$first->server], hosts: false, cache: $store)),
                    count($first->asked),
                    count($second->asked),
                ];
            },
        ),
    ));

    expect($seen)->toBe([['192.0.2.1'], ['192.0.2.2'], ['192.0.2.1'], 1, 1]);
})->with(Backends::runners());

it('asks its only server again at the next lookup after every try found it could not be reached, and gets the answer once the server listens', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function (): array {
        $socket = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($socket->local, ':'), 1);
        $socket->close();
        $dns = new Resolver(servers: ["127.0.0.1:{$port}"], serverTimeout: 5, attempts: 2, hosts: false);
        $first = resolverAttempt(static fn(): array => $dns->query('example.com', Type::A));

        return NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
            static fn(NameServer $server): array => [
                $first instanceof LookupFailed ? array_column($first->tries, 'outcome') : resolverSeen($first),
                resolverSeen(resolverAttempt(static fn(): array => array_map(static fn(RecordInterface $record): string => $record instanceof A ? $record->address : '', $dns->query('example.com', Type::A)))),
                count($server->asked),
            ],
            port: $port,
        );
    }));

    expect($seen)->toBe([['cannot be reached', 'cannot be reached'], ['192.0.2.1'], 1]);
})->with(Paths::both())->with(Backends::runners());

it('remembers a failure for 5 s when a try other than one that could not reach its server is among its tries, with a serverTimeout of 50 ms for the silent one', function (Closure $path, string $reason, Closure $run, Closure $script, string $outcome): void {
    $seen = $path(static fn(): array => $run(static fn(): array => NameServer::serve($script, static function (NameServer $server) use ($outcome): array {
        $socket = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($socket->local, ':'), 1);
        $socket->close();
        $dns = new Resolver(servers: [$server->server, "127.0.0.1:{$port}"], serverTimeout: 0.05, attempts: 1, hosts: false);
        $first = resolverAttempt(static fn(): array => $dns->query('example.com', Type::A));
        $again = resolverAttempt(static fn(): array => $dns->query('example.com', Type::A));

        return [
            $first instanceof LookupFailed ? array_column($first->tries, 'outcome') : resolverSeen($first),
            $again === $first,
            count($server->asked),
            $outcome,
        ];
    })));

    expect($seen)->toBe([[$seen[3], 'cannot be reached'], true, 1, $seen[3]]);
})->with(Paths::both())->with(Backends::runners())->with([
    'refused by its answer' => [static fn(Query $query): string => $query->reply()->rcode(5)->bytes(), 'refused'],
    'silent for its 50 ms' => [static fn(Query $query): ?string => null, 'no reply'],
]);
