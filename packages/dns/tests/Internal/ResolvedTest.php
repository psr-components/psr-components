<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Dns\Events\QuestionAnswered;
use PsrComponents\Dns\Events\QuestionFailed;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Internal\Config;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\Internal\Outcome;
use PsrComponents\Dns\Internal\Platform;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Internal\Resolved;
use PsrComponents\Dns\Internal\Trace;
use PsrComponents\Dns\Internal\Unusable;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Mx;
use PsrComponents\Dns\Record\Ptr;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;
use PsrComponents\Dns\Tests\Support\Machine;
use PsrComponents\Dns\Tests\Support\ResolvedPeer;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

function resolvedTo(ResolvedPeer|string $peer, float $serverTimeout = 5.0, ?Reports $reports = null, int $limit = 32): Resolved
{
    return new Resolved($peer instanceof ResolvedPeer ? $peer->path : $peer, static fn(): float => $serverTimeout, $reports ?? new Reports(), $limit);
}

/** @return list<int> */
function resolvedBytes(string $address): array
{
    return array_map(ord(...), str_split((string) inet_pton($address)));
}

/** @return array<string, mixed> */
function resolvedHost(string $name, string ...$addresses): array
{
    return ['parameters' => ['addresses' => array_map(static fn(string $address): array => ['ifindex' => 2, 'family' => str_contains($address, ':') ? 10 : 2, 'address' => resolvedBytes($address)], array_values($addresses)), 'name' => $name, 'flags' => 1]];
}

function resolvedFamilies(string $name = 'example.com'): Closure
{
    return static fn(string $method, array $parameters): array => $parameters['family'] === 2 ? resolvedHost($name, '192.0.2.1') : resolvedHost($name, '2001:db8::1');
}

/** @return array<string, mixed> */
function resolvedError(string $error, array $parameters = []): array
{
    return ['error' => $error, 'parameters' => (object) $parameters];
}

function resolvedRaw(string $name, int $type, int $ttl, string $rdata): string
{
    return base64_encode(Names::wire($name) . pack('nnNn', $type, 1, $ttl, strlen($rdata)) . $rdata);
}

/** @return array<string, mixed> */
function resolvedRecords(string ...$raws): array
{
    return ['parameters' => ['rrs' => array_map(static fn(string $raw): array => ['ifindex' => 2, 'raw' => $raw], array_values($raws)), 'flags' => 1]];
}

/** @return array{string, int, ?Source, ?string, ?bool, list<string|int>, ?string, mixed} */
function resolvedSeen(Outcome $outcome): array
{
    return [$outcome->name, $outcome->type, $outcome->source, $outcome->server, $outcome->exists, array_map(static fn(RecordInterface $record): string|int => match (true) {
        $record instanceof A, $record instanceof Aaaa => $record->address,
        $record instanceof Mx => $record->preference . ' ' . $record->exchange,
        $record instanceof Ptr => $record->host,
        default => $record->type,
    }, $outcome->records), $outcome->failure === null ? null : $outcome->failure::class, match (true) {
        $outcome->failure instanceof LookupTimedOut => [$outcome->failure->seconds, $outcome->failure->tries],
        $outcome->failure instanceof LookupFailed => $outcome->failure->tries,
        default => null,
    }];
}

/** @return array{string, string, bool}|null */
function resolvedUnusable(Closure $lookup): ?array
{
    try {
        $lookup();
    } catch (Unusable $unusable) {
        return [$unusable->service, $unusable->reason, $unusable->method];
    }

    return null;
}

function resolvedEnded(ResolvedPeer $peer): int
{
    for ($waited = 0; $peer->ended < count($peer->calls) && $waited < 1_000; ++$waited) {
        Task::sleep(0.001);
    }

    return $peer->ended;
}

function resolvedGate(): object
{
    return new class {
        public bool $released = false;

        public readonly Condition $opened;

        public function __construct()
        {
            $this->opened = new Condition();
        }

        public function script(): Closure
        {
            return function (string $method, array $parameters): array {
                if (!$this->released) {
                    $this->opened->wait();
                }

                return $method === 'io.systemd.Resolve.ResolveRecord' ? resolvedRecords(resolvedRaw($parameters['name'], 1, 60, (string) inet_pton('192.0.2.1'))) : resolvedHost($parameters['name'], $parameters['family'] === 2 ? '192.0.2.1' : '2001:db8::1');
            };
        }

        public function release(): void
        {
            $this->released = true;
            $this->opened->wakeAll();
        }
    };
}

/** @return list<array{method: string, parameters: array<mixed>}> */
function resolvedByFamily(ResolvedPeer $peer): array
{
    $calls = $peer->calls;
    usort($calls, static fn(array $one, array $other): int => $one['parameters']['family'] <=> $other['parameters']['family']);

    return $calls;
}

it('asks ResolveHostname once a family, with the two calls in flight together, and gives each family the addresses of its reply', function (Closure $run): void {
    $seen = $run(static function (): array {
        $both = new Condition();
        $state = new stdClass();
        $state->count = 0;
        $state->together = null;

        return ResolvedPeer::serve(
            static function (string $method, array $parameters) use ($both, $state): array {
                if (++$state->count === 1) {
                    $state->together = $both->wait(2);
                } else {
                    $both->wakeAll();
                }

                return resolvedFamilies()($method, $parameters);
            },
            static function (ResolvedPeer $peer) use ($state): array {
                [$a, $aaaa] = resolvedTo($peer)->addresses('example.com', new Trace());

                return [resolvedByFamily($peer), $state->together, resolvedSeen($a), resolvedSeen($aaaa)];
            },
        );
    });
    $path = Machine::path('resolved.sock');

    expect($seen)->toBe([
        [
            ['method' => 'io.systemd.Resolve.ResolveHostname', 'parameters' => ['name' => 'example.com', 'family' => 2]],
            ['method' => 'io.systemd.Resolve.ResolveHostname', 'parameters' => ['name' => 'example.com', 'family' => 10]],
        ],
        true,
        ['example.com', 1, Source::System, $path, true, ['192.0.2.1'], null, null],
        ['example.com', 28, Source::System, $path, true, ['2001:db8::1'], null, null],
    ]);
})->with(Backends::runners());

it('lets IPv6 go 50 ms after a positive IPv4 answer while IPv6 stays silent, well inside a serverTimeout of 5 s, with no failure or event for it, and ends its call', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    [$outcomes, $elapsed, $ended, $calls] = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): ?array => $parameters['family'] === 2 ? resolvedHost('example.com', '192.0.2.1') : null,
        static function (ResolvedPeer $peer) use ($events): array {
            $began = hrtime(true);
            $outcomes = resolvedTo($peer, reports: new Reports(events: $events))->addresses('example.com', new Trace());
            $elapsed = (hrtime(true) - $began) / 1_000_000_000;

            return [array_map(resolvedSeen(...), $outcomes), $elapsed, resolvedEnded($peer), count($peer->calls)];
        },
    ));

    expect($outcomes)->toBe([
        ['example.com', 1, Source::System, Machine::path('resolved.sock'), true, ['192.0.2.1'], null, null],
        ['example.com', 28, null, null, null, [], null, null],
    ])->and($elapsed)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(0.5)
        ->and([$ended, $calls])->toBe([2, 2])
        ->and(array_map(static fn(object $event): string => $event::class, $events->dispatched()))->toBe([QuestionAnswered::class]);
})->with(Backends::runners());

it('sends each method as exactly one JSON object and a NUL, with no flags', function (Closure $run): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => resolvedError('io.systemd.Resolve.NoSuchResourceRecord'),
        static function (ResolvedPeer $peer): array {
            $resolved = resolvedTo($peer);
            $resolved->addresses('example.com', new Trace());
            $resolved->names('192.0.2.1', new Trace());
            $resolved->names('2001:db8::1', new Trace());
            $resolved->records('example.com', 15, new Trace());
            $received = $peer->received;
            sort($received);

            return $received;
        },
    ));

    expect($seen)->toBe([
        '{"method":"io.systemd.Resolve.ResolveAddress","parameters":{"family":10,"address":[32,1,13,184,0,0,0,0,0,0,0,0,0,0,0,1]}}' . "\0",
        '{"method":"io.systemd.Resolve.ResolveAddress","parameters":{"family":2,"address":[192,0,2,1]}}' . "\0",
        '{"method":"io.systemd.Resolve.ResolveHostname","parameters":{"name":"example.com","family":10}}' . "\0",
        '{"method":"io.systemd.Resolve.ResolveHostname","parameters":{"name":"example.com","family":2}}' . "\0",
        '{"method":"io.systemd.Resolve.ResolveRecord","parameters":{"name":"example.com","type":15}}' . "\0",
    ]);
})->with(Backends::runners());

it('sends the name as it was given, and gives every address of a family under the name the reply carries, with a TTL of 0', function (Closure $run): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => $parameters['family'] === 2 ? resolvedHost('www.example.com.', '192.0.2.1', '192.0.2.2') : resolvedHost('www.example.com', '2001:db8::1', '2001:db8::2'),
        static function (ResolvedPeer $peer): array {
            [$a, $aaaa] = resolvedTo($peer)->addresses('example.com.', new Trace());

            return [array_column(resolvedByFamily($peer), 'parameters'), resolvedSeen($a), resolvedSeen($aaaa), array_map(static fn(RecordInterface $record): array => [$record->name, $record->type, $record->ttl, $record->data], [...$a->records, ...$aaaa->records]), [$a->ttl, $aaaa->ttl]];
        },
    ));
    $path = Machine::path('resolved.sock');

    expect($seen)->toBe([
        [['name' => 'example.com.', 'family' => 2], ['name' => 'example.com.', 'family' => 10]],
        ['example.com', 1, Source::System, $path, true, ['192.0.2.1', '192.0.2.2'], null, null],
        ['example.com', 28, Source::System, $path, true, ['2001:db8::1', '2001:db8::2'], null, null],
        [
            ['www.example.com', 1, 0, inet_pton('192.0.2.1')],
            ['www.example.com', 1, 0, inet_pton('192.0.2.2')],
            ['www.example.com', 28, 0, inet_pton('2001:db8::1')],
            ['www.example.com', 28, 0, inet_pton('2001:db8::2')],
        ],
        [0, 0],
    ]);
})->with(Backends::runners());

it('gives a link-local IPv6 address the interface index of its entry as its zone, one Config accepts, and no other address one', function (Closure $run): void {
    $entry = static fn(string $address, array $index): array => [...$index, 'family' => str_contains($address, ':') ? 10 : 2, 'address' => resolvedBytes($address)];
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => ['parameters' => ['name' => 'printer.example', 'addresses' => $parameters['family'] === 2
            ? [$entry('169.254.1.8', ['ifindex' => 3])]
            : [
                $entry('fe80::1', ['ifindex' => 3]),
                $entry('febf::2', ['ifindex' => 3]),
                $entry('fe80::3', ['ifindex' => 0]),
                $entry('fe80::4', ['ifindex' => null]),
                $entry('fe80::5', []),
                $entry('fe80::6', ['ifindex' => -1]),
                $entry('fec0::7', ['ifindex' => 3]),
                $entry('2001:db8::8', ['ifindex' => 3]),
            ]]],
        static function (ResolvedPeer $peer): array {
            [$a, $aaaa] = resolvedTo($peer)->addresses('printer.example', new Trace());

            return [resolvedSeen($a)[5], resolvedSeen($aaaa)[5], Config::ip('fe80::1%3'), Config::canonical('fe80::1%3'), $aaaa->records[0]->data === inet_pton('fe80::1')];
        },
    ));

    expect($seen)->toBe([
        ['169.254.1.8'],
        ['fe80::1%3', 'febf::2%3', 'fe80::3', 'fe80::4', 'fe80::5', 'fe80::6', 'fec0::7', '2001:db8::8'],
        true,
        'fe80::1%3',
        true,
    ]);
})->with(Backends::runners());

it('gives the outcome each error of io.systemd.Resolve stands for to the family it answers, and leaves the other family whole', function (Closure $run, array $error, array $expected): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => $parameters['family'] === 2 ? $error : resolvedHost('example.com', '2001:db8::1'),
        static fn(ResolvedPeer $peer): array => array_map(resolvedSeen(...), resolvedTo($peer)->addresses('example.com', new Trace())),
    ));
    $path = Machine::path('resolved.sock');
    array_walk_recursive($expected, static function (mixed &$value) use ($path): void {
        $value = $value === 'socket' ? $path : $value;
    });

    expect($seen)->toBe([
        ['example.com', 1, Source::System, $path, ...$expected],
        ['example.com', 28, Source::System, $path, true, ['2001:db8::1'], null, null],
    ]);
})->with(Backends::runners())->with([
    'no such name' => [resolvedError('io.systemd.Resolve.DNSError', ['rcode' => 3]), [false, [], null, null]],
    'no such name, with an extended error' => [resolvedError('io.systemd.Resolve.DNSError', ['rcode' => 3, 'extendedDNSErrorCode' => 22, 'extendedDNSErrorMessage' => 'none']), [false, [], null, null]],
    'no record of the family' => [resolvedError('io.systemd.Resolve.NoSuchResourceRecord'), [true, [], null, null]],
    'the servers timed out' => [resolvedError('io.systemd.Resolve.QueryTimedOut'), [null, [], LookupTimedOut::class, [5.0, [['server' => 'socket', 'outcome' => 'io.systemd.Resolve.QueryTimedOut']]]]],
    'a server failure' => [resolvedError('io.systemd.Resolve.DNSError', ['rcode' => 2]), [null, [], LookupFailed::class, [['server' => 'socket', 'outcome' => 'io.systemd.Resolve.DNSError (rcode 2)']]]],
    'a refusal' => [resolvedError('io.systemd.Resolve.DNSError', ['rcode' => 5]), [null, [], LookupFailed::class, [['server' => 'socket', 'outcome' => 'io.systemd.Resolve.DNSError (rcode 5)']]]],
    'no servers' => [resolvedError('io.systemd.Resolve.NoNameServers'), [null, [], LookupFailed::class, [['server' => 'socket', 'outcome' => 'io.systemd.Resolve.NoNameServers']]]],
    'a failed validation' => [resolvedError('io.systemd.Resolve.DNSSECValidationFailed', ['result' => 'signature-expired']), [null, [], LookupFailed::class, [['server' => 'socket', 'outcome' => 'io.systemd.Resolve.DNSSECValidationFailed']]]],
]);

it('maps the errors of io.systemd.Resolve the same way for records() and names()', function (Closure $run): void {
    $count = new stdClass();
    $count->calls = 0;
    $errors = [resolvedError('io.systemd.Resolve.DNSError', ['rcode' => 3]), resolvedError('io.systemd.Resolve.NoSuchResourceRecord'), resolvedError('io.systemd.Resolve.QueryTimedOut'), resolvedError('io.systemd.Resolve.NoNameServers')];
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => $errors[intdiv($count->calls++, 2)],
        static function (ResolvedPeer $peer) use ($errors): array {
            $resolved = resolvedTo($peer);
            $seen = [];

            foreach ($errors as $error) {
                $seen[] = [resolvedSeen($resolved->records('example.com', 16, new Trace())), resolvedSeen($resolved->names('192.0.2.1', new Trace()))];
            }

            return $seen;
        },
    ));
    $path = Machine::path('resolved.sock');
    $seen = array_map(static fn(array $pair): array => array_map(static fn(array $outcome): array => array_slice($outcome, 4), $pair), $seen);

    expect($seen)->toBe([
        [[false, [], null, null], [false, [], null, null]],
        [[true, [], null, null], [true, [], null, null]],
        [[null, [], LookupTimedOut::class, [5.0, [['server' => $path, 'outcome' => 'io.systemd.Resolve.QueryTimedOut']]]], [null, [], LookupTimedOut::class, [5.0, [['server' => $path, 'outcome' => 'io.systemd.Resolve.QueryTimedOut']]]]],
        [[null, [], LookupFailed::class, [['server' => $path, 'outcome' => 'io.systemd.Resolve.NoNameServers']]], [null, [], LookupFailed::class, [['server' => $path, 'outcome' => 'io.systemd.Resolve.NoNameServers']]]],
    ]);
})->with(Backends::runners());

it('asks ResolveAddress for the bytes of an address and makes a PTR record of each name that can be one', function (Closure $run): void {
    $names = static fn(string ...$names): array => ['parameters' => ['names' => array_map(static fn(string $name): array => ['ifindex' => 2, 'name' => $name], array_values($names))]];
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => $parameters['family'] === 2
            ? $names('host.example.com', 'alias.example.com.', 'bad..example', str_repeat('a', 64) . '.example', '', 'with\032space.example', '\065lpha.example')
            : ['parameters' => ['names' => [['name' => 'six.example.com']]]],
        static function (ResolvedPeer $peer): array {
            $resolved = resolvedTo($peer);
            $four = $resolved->names('192.0.2.1', new Trace());
            $six = $resolved->names('2001:db8::1', new Trace());

            return [
                array_column($peer->calls, 'parameters'),
                resolvedSeen($four),
                resolvedSeen($six),
                array_map(static fn(RecordInterface $record): array => [$record->name, $record->type, $record->ttl, $record->data], $four->records),
            ];
        },
    ));
    $path = Machine::path('resolved.sock');

    expect($seen)->toBe([
        [['family' => 2, 'address' => [192, 0, 2, 1]], ['family' => 10, 'address' => resolvedBytes('2001:db8::1')]],
        ['1.2.0.192.in-addr.arpa', 12, Source::System, $path, true, ['host.example.com', 'alias.example.com', 'with\032space.example', 'Alpha.example'], null, null],
        ['1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa', 12, Source::System, $path, true, ['six.example.com'], null, null],
        [
            ['1.2.0.192.in-addr.arpa', 12, 0, "\4host\7example\3com\0"],
            ['1.2.0.192.in-addr.arpa', 12, 0, "\5alias\7example\3com\0"],
            ['1.2.0.192.in-addr.arpa', 12, 0, "\012with space\7example\0"],
            ['1.2.0.192.in-addr.arpa', 12, 0, "\5Alpha\7example\0"],
        ],
    ]);
})->with(Backends::runners());

it('asks ResolveRecord for exactly the name and type and decodes each raw record of that type', function (Closure $run): void {
    $mx = base64_encode("\x07example\x03com\x00" . pack('nnNn', 15, 1, 300, 20) . "\x00\x0a\x04mail\x07example\x03com\x00");
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => resolvedRecords($mx, resolvedRaw('example.com', 5, 300, Names::wire('other.example')), resolvedRaw('example.com', 15, 60, "\0\x14" . Names::wire('mx2.example.com'))),
        static function (ResolvedPeer $peer): array {
            $outcome = resolvedTo($peer)->records('example.com', 15, new Trace());

            return [$peer->calls, resolvedSeen($outcome), array_map(static fn(RecordInterface $record): array => [$record->name, $record->ttl], $outcome->records), $outcome->ttl];
        },
    ));

    expect($seen)->toBe([
        [['method' => 'io.systemd.Resolve.ResolveRecord', 'parameters' => ['name' => 'example.com', 'type' => 15]]],
        ['example.com', 15, Source::System, Machine::path('resolved.sock'), true, ['10 mail.example.com', '20 mx2.example.com'], null, null],
        [['example.com', 300], ['example.com', 60]],
        0,
    ]);
})->with(Backends::runners());

it('keeps every record of the reply, each of its own type, for a question of type ANY', function (Closure $run): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => resolvedRecords(resolvedRaw('example.com', 1, 60, (string) inet_pton('192.0.2.1')), resolvedRaw('example.com', 28, 60, (string) inet_pton('2001:db8::1')), resolvedRaw('example.com', 15, 60, "\0\x0a" . Names::wire('mx.example.com'))),
        static function (ResolvedPeer $peer): array {
            $outcome = resolvedTo($peer)->records('example.com.', 255, new Trace());

            return [$peer->calls[0]['parameters'], resolvedSeen($outcome), array_map(static fn(RecordInterface $record): int => $record->type, $outcome->records)];
        },
    ));

    expect($seen)->toBe([
        ['name' => 'example.com.', 'type' => 255],
        ['example.com', 255, Source::System, Machine::path('resolved.sock'), true, ['192.0.2.1', '2001:db8::1', '10 mx.example.com'], null, null],
        [1, 28, 15],
    ]);
})->with(Backends::runners());

it('gives a link-local AAAA record of a query the interface index of its entry as its zone, one Config accepts, as addresses() does, and no other record one', function (Closure $run): void {
    $entry = static fn(string $address, array $index): array => [...$index, 'raw' => resolvedRaw('printer.example', str_contains($address, ':') ? 28 : 1, 60, (string) inet_pton($address))];
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => ['parameters' => ['rrs' => $parameters['type'] === 255
            ? [$entry('169.254.1.9', ['ifindex' => 3]), $entry('fe80::1', ['ifindex' => 3])]
            : [
                $entry('fe80::1', ['ifindex' => 3]),
                $entry('febf::2', ['ifindex' => 3]),
                $entry('fe80::3', ['ifindex' => 0]),
                $entry('fe80::4', ['ifindex' => null]),
                $entry('fe80::5', []),
                $entry('fe80::6', ['ifindex' => -1]),
                $entry('fec0::7', ['ifindex' => 3]),
                $entry('2001:db8::8', ['ifindex' => 3]),
            ]]],
        static function (ResolvedPeer $peer): array {
            $resolved = resolvedTo($peer);
            $aaaa = $resolved->records('printer.example', 28, new Trace());
            $any = $resolved->records('printer.example', 255, new Trace());
            $first = $aaaa->records[0];

            return [resolvedSeen($aaaa)[5], resolvedSeen($any)[5], [$first->name, $first->type, $first->ttl, $first->data === inet_pton('fe80::1')], Config::ip('fe80::1%3'), Config::canonical('fe80::1%3')];
        },
    ));

    expect($seen)->toBe([
        ['fe80::1%3', 'febf::2%3', 'fe80::3', 'fe80::4', 'fe80::5', 'fe80::6', 'fec0::7', '2001:db8::8'],
        ['169.254.1.9', 'fe80::1%3'],
        ['printer.example', 28, 60, true],
        true,
        'fe80::1%3',
    ]);
})->with(Backends::runners());

it('fails as an answer the zone gave, with a malformed reply as its try, a record the decoder refuses or a reply name that is no name, while the other family still answers', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => match (true) {
            $method === 'io.systemd.Resolve.ResolveRecord' && $parameters['type'] === 1 => resolvedRecords(resolvedRaw('example.com', 1, 60, (string) inet_pton('192.0.2.1')), base64_encode(Names::wire('example.com') . pack('nnNn', 1, 1, 60, 5) . "\x7f\0\0\1\0")),
            $method === 'io.systemd.Resolve.ResolveRecord' => resolvedRecords(base64_encode(Names::wire('example.com') . pack('nnNn', 15, 1, 60, 4) . "\0\x0a\0\0" . 'x')),
            $parameters['family'] === 2 => resolvedHost('bad..example', '192.0.2.1'),
            default => resolvedHost('example.com', '2001:db8::1'),
        },
        static function (ResolvedPeer $peer) use ($events): array {
            $resolved = resolvedTo($peer, reports: new Reports(events: $events));
            [$a, $aaaa] = $resolved->addresses('example.com', new Trace());

            return [
                resolvedSeen($a),
                resolvedSeen($aaaa),
                resolvedSeen($resolved->records('example.com', 1, new Trace())),
                resolvedSeen($resolved->records('example.com', 15, new Trace())),
                array_map(static fn(object $event): string => $event::class, $events->dispatched()),
            ];
        },
    ));
    $path = Machine::path('resolved.sock');
    $tries = [['server' => $path, 'outcome' => 'malformed reply']];

    $events = $seen[4];
    sort($events);

    expect(array_slice($seen, 0, 4))->toBe([
        ['example.com', 1, Source::System, $path, null, [], LookupFailed::class, $tries],
        ['example.com', 28, Source::System, $path, true, ['2001:db8::1'], null, null],
        ['example.com', 1, Source::System, $path, null, [], LookupFailed::class, $tries],
        ['example.com', 15, Source::System, $path, null, [], LookupFailed::class, $tries],
    ])->and($events)->toBe([QuestionAnswered::class, QuestionFailed::class, QuestionFailed::class, QuestionFailed::class]);
})->with(Backends::runners());

it('throws Unusable with method true for each method the service does not have, and asks for ResolveRecord again on the next query, since System is what remembers', function (Closure $run): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => resolvedError('org.varlink.service.MethodNotFound', ['method' => $method]),
        static function (ResolvedPeer $peer): array {
            $resolved = resolvedTo($peer);
            $addresses = resolvedUnusable(static fn(): array => $resolved->addresses('example.com', new Trace()));
            $names = resolvedUnusable(static fn(): Outcome => $resolved->names('192.0.2.1', new Trace()));
            $records = resolvedUnusable(static fn(): Outcome => $resolved->records('example.com', 1, new Trace()));
            $again = resolvedUnusable(static fn(): Outcome => $resolved->records('example.com', 1, new Trace()));

            return [$addresses, $names, $records, $again, count(array_filter($peer->calls, static fn(array $call): bool => $call['method'] === 'io.systemd.Resolve.ResolveRecord'))];
        },
    ));

    expect($seen)->toBe([
        ['systemd-resolved', 'it has no method io.systemd.Resolve.ResolveHostname', true],
        ['systemd-resolved', 'it has no method io.systemd.Resolve.ResolveAddress', true],
        ['systemd-resolved', 'it has no method io.systemd.Resolve.ResolveRecord', true],
        ['systemd-resolved', 'it has no method io.systemd.Resolve.ResolveRecord', true],
        2,
    ]);
})->with(Backends::runners());

it('finds the service unusable when nothing listens on its path, or the path is one the sockets refuse', function (Closure $run, string $file): void {
    $path = Machine::path($file);
    $seen = $run(static fn(): array => [
        resolvedUnusable(static fn(): array => resolvedTo($path)->addresses('example.com', new Trace())),
        resolvedUnusable(static fn(): Outcome => resolvedTo($path)->records('example.com', 1, new Trace())),
        resolvedUnusable(static fn(): Outcome => resolvedTo($path)->names('192.0.2.1', new Trace())),
    ]);

    foreach ($seen as $unusable) {
        expect($unusable)->not->toBeNull()
            ->and($unusable[0] ?? null)->toBe('systemd-resolved')
            ->and($unusable[1] ?? '')->toStartWith('its socket at ' . $path . ' failed: ')
            ->and($unusable[2] ?? null)->toBeFalse();
    }
})->with(Backends::runners())->with(['nothing listens' => 'none.sock', 'over 107 bytes' => str_repeat('a', 108)]);

it('finds the service unusable when it answers outside its protocol, and reports nothing', function (Closure $run, Closure $answer, string $reason): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        $answer,
        static fn(ResolvedPeer $peer): array => [
            resolvedUnusable(static fn(): array => resolvedTo($peer, reports: new Reports(events: $events))->addresses('example.com', new Trace())),
            resolvedUnusable(static fn(): Outcome => resolvedTo($peer, reports: new Reports(events: $events))->records('example.com', 1, new Trace())),
        ],
    ));

    expect($seen)->toBe([['systemd-resolved', sprintf($reason, 'ResolveHostname'), false], ['systemd-resolved', sprintf($reason, 'ResolveRecord'), false]])
        ->and($events->dispatched())->toBe([]);
})->with(Backends::runners())->with([
    'an end before anything' => [static fn(string $method, array $parameters): Closure => static function (Connection $connection): void {
        $connection->close();
    }, 'it ended the connection before the reply was done'],
    'an end before the NUL' => [static fn(string $method, array $parameters): Closure => static function (Connection $connection): void {
        $connection->write('{"parameters":{}}');
        $connection->close();
    }, 'it ended the connection before the reply was done'],
    'more than 1 MiB with no NUL' => [static fn(string $method, array $parameters): Closure => static function (Connection $connection): void {
        $connection->write(str_repeat(' ', 1_048_577));
        $connection->close();
    }, 'a reply is longer than 1048576 bytes'],
    'more than 1 MiB before its NUL' => [static fn(string $method, array $parameters): string => '{"parameters":{},"pad":"' . str_repeat('x', 1_048_577 - 26) . '"}' . "\0", 'a reply is longer than 1048576 bytes'],
    'not JSON' => [static fn(string $method, array $parameters): string => "nope\0", 'a reply is not a JSON object of fewer than 16 levels: nope'],
    'nothing before the NUL' => [static fn(string $method, array $parameters): string => "\0", 'a reply is not a JSON object of fewer than 16 levels: '],
    'a JSON list' => [static fn(string $method, array $parameters): string => "[1,2]\0", 'a reply is not a JSON object of fewer than 16 levels: [1,2]'],
    'a JSON string' => [static fn(string $method, array $parameters): string => "\"x\"\0", 'a reply is not a JSON object of fewer than 16 levels: "x"'],
    'null' => [static fn(string $method, array $parameters): string => "null\0", 'a reply is not a JSON object of fewer than 16 levels: null'],
    'bytes that are not UTF-8' => [static fn(string $method, array $parameters): string => "{\"error\":\"\xff\"}\0", 'a reply is not a JSON object of fewer than 16 levels: {"error":"\377"}'],
    'an object of 16 levels' => [static fn(string $method, array $parameters): string => '{"parameters":' . str_repeat('[', 15) . str_repeat(']', 15) . "}\0", 'a reply is not a JSON object of fewer than 16 levels: {"parameters":[[[[[[[[[[[[[[[]]]]]]]]]]]]]]]}'],
    'an error outside io.systemd.Resolve' => [static fn(string $method, array $parameters): array => resolvedError('org.varlink.service.InvalidParameter', ['parameter' => 'name']), 'it answered %s with the error org.varlink.service.InvalidParameter: {"error":"org.varlink.service.InvalidParameter","parameters":{"parameter":"name"}}'],
    'an error that shares only the prefix' => [static fn(string $method, array $parameters): array => resolvedError('io.systemd.ResolveX.Failed'), 'it answered %s with the error io.systemd.ResolveX.Failed: {"error":"io.systemd.ResolveX.Failed","parameters":{}}'],
]);

it('finds the service unusable on a reply that is not of the shape its method returns, and shows the start of the reply', function (Closure $run, string $method, mixed $reply): void {
    $seen = $run(static fn(): ?array => ResolvedPeer::serve(
        static fn(string $called, array $parameters): array|string => $reply,
        static fn(ResolvedPeer $peer): ?array => resolvedUnusable(match ($method) {
            'ResolveHostname' => static fn(): array => resolvedTo($peer)->addresses('example.com', new Trace()),
            'ResolveAddress' => static fn(): Outcome => resolvedTo($peer)->names('192.0.2.1', new Trace()),
            default => static fn(): Outcome => resolvedTo($peer)->records('example.com', 1, new Trace()),
        }),
    ));
    $sent = is_string($reply) ? substr($reply, 0, -1) : json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $shown = strlen($sent) > 200 ? addcslashes(substr($sent, 0, 200), "\0..\37\177..\377") . sprintf(' (%d bytes in all)', strlen($sent)) : addcslashes($sent, "\0..\37\177..\377");

    expect($seen)->toBe(['systemd-resolved', sprintf('a reply to %s is not of the shape the method returns: %s', $method, $shown), false]);
})->with(Backends::runners())->with(static function (): array {
    $address = static fn(array $entry): array => ['parameters' => ['addresses' => [$entry], 'name' => 'example.com']];
    $four = ['ifindex' => 2, 'family' => 2, 'address' => [192, 0, 2, 1]];

    return [
        'no parameters' => ['ResolveHostname', ['flags' => 1]],
        'parameters of 15 levels, which are read' => ['ResolveHostname', '{"parameters":' . str_repeat('[', 14) . str_repeat(']', 14) . "}\0"],
        'parameters that are a list' => ['ResolveHostname', ['parameters' => [1, 2]]],
        'parameters that are a string' => ['ResolveHostname', ['parameters' => 'x']],
        'an error that is not a string' => ['ResolveHostname', ['error' => 1, 'parameters' => (object) []]],
        'an error that is no Varlink name' => ['ResolveHostname', resolvedError('io.systemd.Resolve.No Such')],
        'an error name over 255 bytes' => ['ResolveHostname', resolvedError('io.systemd.Resolve.' . str_repeat('A', 237))],
        'a DNS error with no rcode' => ['ResolveHostname', resolvedError('io.systemd.Resolve.DNSError')],
        'a DNS error with an rcode that is a string' => ['ResolveHostname', resolvedError('io.systemd.Resolve.DNSError', ['rcode' => '3'])],
        'a DNS error with an rcode of 4096' => ['ResolveHostname', resolvedError('io.systemd.Resolve.DNSError', ['rcode' => 4096])],
        'a DNS error with an rcode of -1' => ['ResolveHostname', resolvedError('io.systemd.Resolve.DNSError', ['rcode' => -1])],
        'a DNS error whose parameters are a string' => ['ResolveHostname', ['error' => 'io.systemd.Resolve.DNSError', 'parameters' => 'x']],
        'no addresses' => ['ResolveHostname', ['parameters' => ['name' => 'example.com']]],
        'addresses that are an object' => ['ResolveHostname', ['parameters' => ['addresses' => ['a' => $four], 'name' => 'example.com']]],
        'an address entry that is a number' => ['ResolveHostname', ['parameters' => ['addresses' => [1], 'name' => 'example.com']]],
        'no family' => ['ResolveHostname', $address(['address' => [192, 0, 2, 1]])],
        'a family that is a string' => ['ResolveHostname', $address([...$four, 'family' => '2'])],
        'a family other than the one asked' => ['ResolveHostname', $address([...$four, 'family' => 10, 'address' => resolvedBytes('2001:db8::1')])],
        'an address of 3 bytes' => ['ResolveHostname', $address([...$four, 'address' => [192, 0, 2]])],
        'an address of 16 bytes for IPv4' => ['ResolveHostname', $address([...$four, 'address' => resolvedBytes('2001:db8::1')])],
        'an address byte of 256' => ['ResolveHostname', $address([...$four, 'address' => [192, 0, 2, 256]])],
        'an address byte of -1' => ['ResolveHostname', $address([...$four, 'address' => [192, 0, 2, -1]])],
        'an address byte that is a string' => ['ResolveHostname', $address([...$four, 'address' => [192, 0, 2, '1']])],
        'an address byte that is a float' => ['ResolveHostname', $address([...$four, 'address' => [192, 0, 2, 1.0]])],
        'an address that is a string' => ['ResolveHostname', $address([...$four, 'address' => '192.0.2.1'])],
        'an address that is an object' => ['ResolveHostname', $address([...$four, 'address' => ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4]])],
        'an ifindex that is a string' => ['ResolveHostname', $address([...$four, 'ifindex' => '2'])],
        'an ifindex past 64 bits' => ['ResolveHostname', '{"parameters":{"addresses":[{"ifindex":99999999999999999999,"family":2,"address":[192,0,2,1]}],"name":"example.com"}}' . "\0"],
        'no name' => ['ResolveHostname', ['parameters' => ['addresses' => [$four]]]],
        'a name that is a number' => ['ResolveHostname', ['parameters' => ['addresses' => [$four], 'name' => 1]]],
        '4,097 addresses' => ['ResolveHostname', ['parameters' => ['addresses' => array_fill(0, 4_097, $four), 'name' => 'example.com']]],
        'no names' => ['ResolveAddress', ['parameters' => ['flags' => 1]]],
        'a names entry that is a string' => ['ResolveAddress', ['parameters' => ['names' => ['host.example']]]],
        'a names entry with no name' => ['ResolveAddress', ['parameters' => ['names' => [['ifindex' => 2]]]]],
        'a names entry whose name is a list' => ['ResolveAddress', ['parameters' => ['names' => [['name' => ['host']]]]]],
        'a names entry whose ifindex is a string' => ['ResolveAddress', ['parameters' => ['names' => [['ifindex' => 'eth0', 'name' => 'host.example']]]]],
        '4,097 names' => ['ResolveAddress', ['parameters' => ['names' => array_fill(0, 4_097, ['name' => 'host.example'])]]],
        'no rrs' => ['ResolveRecord', ['parameters' => ['flags' => 1]]],
        'an rrs entry that is a string' => ['ResolveRecord', ['parameters' => ['rrs' => ['AAAA']]]],
        'an rrs entry with no raw' => ['ResolveRecord', ['parameters' => ['rrs' => [['ifindex' => 2]]]]],
        'an rrs entry whose ifindex is a string' => ['ResolveRecord', ['parameters' => ['rrs' => [['ifindex' => 'eth0', 'raw' => resolvedRaw('example.com', 1, 60, "\x7f\0\0\1")]]]]],
        'a raw that is a number' => ['ResolveRecord', ['parameters' => ['rrs' => [['raw' => 1]]]]],
        'a raw that is not base64' => ['ResolveRecord', ['parameters' => ['rrs' => [['raw' => 'not base64!']]]]],
        '4,097 records' => ['ResolveRecord', ['parameters' => ['rrs' => array_fill(0, 4_097, ['raw' => resolvedRaw('example.com', 1, 60, "\x7f\0\0\1")])]]],
    ];
});

it('takes a list of 4,096 entries and a reply of exactly 1 MiB before its NUL', function (Closure $run): void {
    $raw = resolvedRaw('example.com', 1, 60, "\x7f\0\0\1");
    $body = json_encode(resolvedRecords(...array_fill(0, 4_096, $raw)), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $padded = substr($body, 0, -1) . ',"pad":"' . str_repeat('x', 1_048_576 - strlen($body) - 9) . '"}';
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): string => $padded . "\0",
        static fn(ResolvedPeer $peer): array => [strlen($padded), count(resolvedTo($peer)->records('example.com', 1, new Trace())->records)],
    ));

    expect($seen)->toBe([1_048_576, 4_096]);
})->with(Backends::runners());

it('reads a reply that arrives in pieces, here 50 ms apart within a serverTimeout of 5 s', function (Closure $run): void {
    $bytes = json_encode(resolvedRecords(resolvedRaw('example.com', 1, 60, (string) inet_pton('192.0.2.1'))), JSON_THROW_ON_ERROR) . "\0";
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): Closure => static function (Connection $connection) use ($bytes): void {
            foreach ([[0, 1], [1, 20], [21, null]] as [$from, $length]) {
                $connection->write(substr($bytes, $from, $length));
                new Condition()->wait(0.05);
            }
        },
        static fn(ResolvedPeer $peer): array => resolvedSeen(resolvedTo($peer)->records('example.com', 1, new Trace()))[5],
    ));

    expect($seen)->toBe(['192.0.2.1']);
})->with(Backends::runners());

it('times out each family of a service that accepts and says nothing, or sends a reply without its NUL, after its serverTimeout (one timer of 50 ms, a lower bound), and throws no Unusable', function (Closure $run, ?string $answer): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): ?string => $answer,
        static function (ResolvedPeer $peer): array {
            $trace = new Trace();
            $began = hrtime(true);
            [$a, $aaaa] = resolvedTo($peer, 0.05)->addresses('example.com', $trace);
            $waited = (hrtime(true) - $began) / 1e9;

            return [resolvedSeen($a), resolvedSeen($aaaa), $trace->tries(), $waited >= 0.05];
        },
    ));
    $path = Machine::path('resolved.sock');
    $try = ['server' => $path, 'outcome' => 'no reply'];

    expect($seen)->toBe([
        ['example.com', 1, Source::System, $path, null, [], LookupTimedOut::class, [0.05, [$try]]],
        ['example.com', 28, Source::System, $path, null, [], LookupTimedOut::class, [0.05, [$try]]],
        [$try, $try],
        true,
    ]);
})->with(Backends::runners())->with(['nothing' => [null], 'a reply without its NUL' => ['{"parameters":{"addresses":[]']]);

it('reports each outcome with the system as its source and the socket as its server', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => $parameters['family'] === 2 ? resolvedHost('example.com', '192.0.2.1') : resolvedError('io.systemd.Resolve.NoNameServers'),
        static fn(ResolvedPeer $peer): array => resolvedTo($peer, reports: new Reports(events: $events))->addresses('example.com', new Trace()),
    ));
    $seen = array_map(static fn(object $event): array => $event instanceof QuestionAnswered || $event instanceof QuestionFailed ? [$event::class, $event->name, $event->type, $event->source, $event->server] : [], $events->dispatched());
    usort($seen, static fn(array $one, array $other): int => $one[2] <=> $other[2]);

    expect($seen)->toBe([
        [QuestionAnswered::class, 'example.com', 1, Source::System, Machine::path('resolved.sock')],
        [QuestionFailed::class, 'example.com', 28, Source::System, Machine::path('resolved.sock')],
    ]);
})->with(Backends::runners());

it('marks each try cut off and lets the cancellation through when the caller\'s scope ends first (50 ms against a serverTimeout of 5 s)', function (Closure $run): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): ?array => null,
        static function (ResolvedPeer $peer): array {
            $trace = new Trace();

            try {
                Scope::open(static fn(): array => resolvedTo($peer)->addresses('example.com', $trace), timeout: 0.05);
            } catch (TimedOut $timedOut) {
                return [$timedOut->seconds, $trace->tries()];
            }

            return [];
        },
    ));
    $try = ['server' => Machine::path('resolved.sock'), 'outcome' => 'cut off'];

    expect($seen)->toBe([0.05, [$try, $try]]);
})->with(Backends::runners());

it('ends the calls in flight with ResolverClosed once another task closes, without waiting for their serverTimeout of 60 s, and refuses every call after, however often close() is called', function (Closure $run): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): ?array => null,
        static fn(ResolvedPeer $peer): array => Scope::open(static function (Scope $scope) use ($peer): array {
            $resolved = resolvedTo($peer, 60.0);
            $lookup = static function (Closure $call): string {
                try {
                    $call();

                    return 'answered';
                } catch (ResolverClosed) {
                    return 'closed';
                }
            };
            $task = $scope->spawn(static fn(): string => $lookup(static fn(): array => $resolved->addresses('example.com', new Trace())));

            while (count($peer->calls) < 2) {
                Task::sleep(0.001);
            }

            $resolved->close();
            $resolved->close();

            return [
                $task->await(),
                $lookup(static fn(): array => $resolved->addresses('example.com', new Trace())),
                $lookup(static fn(): Outcome => $resolved->records('example.com', 15, new Trace())),
                $lookup(static fn(): Outcome => $resolved->names('192.0.2.1', new Trace())),
                count($peer->calls),
            ];
        }),
    ));

    expect($seen)->toBe(['closed', 'closed', 'closed', 'closed', 2]);
})->with(Backends::runners());

it('holds no more calls to the service at once than its limit through a 50 ms window, twice the 25 ms a macOS runner wakes late, and answers every one once released', function (Closure $run, ?int $limit, int $asking): void {
    $gate = resolvedGate();
    $held = $limit ?? 32;
    $seen = $run(static fn(): array => ResolvedPeer::serve($gate->script(), static function (ResolvedPeer $peer) use ($gate, $limit, $held, $asking): array {
        $resolved = $limit === null ? resolvedTo($peer) : resolvedTo($peer, limit: $limit);

        return Scope::open(static function (Scope $scope) use ($resolved, $peer, $gate, $held, $asking): array {
            $tasks = array_map(static fn(int $number): Task => $scope->spawn(static fn(): int => count($resolved->records("q{$number}.example", 1, new Trace())->records)), range(1, $asking));

            while (count($peer->calls) < $held) {
                Task::sleep(0.001);
            }

            Task::sleep(0.05);
            $during = count($peer->calls);
            $gate->release();

            return [$during, array_sum(array_map(static fn(Task $task): mixed => $task->await(), $tasks)), count($peer->calls)];
        });
    }));

    expect($seen)->toBe([$held, $asking, $asking]);
})->with(Backends::runners())->with([
    'a limit of 2 handed in, five calls' => [2, 5],
    'the default of 32, thirty-three calls' => [null, 33],
]);

it('counts each of the two calls of addresses() against the limit, so a limit of 1 holds the second until the first is answered (a 50 ms window)', function (Closure $run): void {
    $gate = resolvedGate();
    $seen = $run(static fn(): array => ResolvedPeer::serve($gate->script(), static fn(ResolvedPeer $peer): array => Scope::open(static function (Scope $scope) use ($peer, $gate): array {
        $resolved = resolvedTo($peer, limit: 1);
        $task = $scope->spawn(static fn(): array => array_map(static fn(Outcome $outcome): array => resolvedSeen($outcome)[5], $resolved->addresses('example.com', new Trace())));

        while ($peer->calls === []) {
            Task::sleep(0.001);
        }

        Task::sleep(0.05);
        $during = count($peer->calls);
        $gate->release();

        return [$during, $task->await(), count($peer->calls)];
    })));

    expect($seen)->toBe([1, [['192.0.2.1'], ['2001:db8::1']], 2]);
})->with(Backends::runners());

it('starts the serverTimeout of a call when it has its turn, so a call that waited out another call\'s silence of 200 ms still has its own 200 ms for a reply sent at once', function (Closure $run): void {
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): ?array => $parameters['name'] === 'first.example' ? null : resolvedRecords(resolvedRaw($parameters['name'], 1, 60, (string) inet_pton('192.0.2.1'))),
        static fn(ResolvedPeer $peer): array => Scope::open(static function (Scope $scope) use ($peer): array {
            $resolved = resolvedTo($peer, 0.2, limit: 1);
            $first = $scope->spawn(static fn(): array => resolvedSeen($resolved->records('first.example', 1, new Trace())));
            $second = $scope->spawn(static fn(): array => resolvedSeen($resolved->records('second.example', 1, new Trace())));

            return [$first->await()[6], $second->await()[5]];
        }),
    ));

    expect($seen)->toBe([LookupTimedOut::class, ['192.0.2.1']]);
})->with(Backends::runners());

it('ends with ResolverClosed every call that waits its turn when close() arrives, and sends none of them', function (Closure $run): void {
    $gate = resolvedGate();
    $seen = $run(static fn(): array => ResolvedPeer::serve($gate->script(), static fn(ResolvedPeer $peer): array => Scope::open(static function (Scope $scope) use ($peer): array {
        $resolved = resolvedTo($peer, 60.0, limit: 1);
        $tasks = array_map(static fn(int $number): Task => $scope->spawn(static function () use ($resolved, $number): string {
            try {
                $resolved->records("q{$number}.example", 1, new Trace());

                return 'answered';
            } catch (ResolverClosed) {
                return 'closed';
            }
        }), range(1, 3));

        while ($peer->calls === []) {
            Task::sleep(0.001);
        }

        $resolved->close();

        return [array_map(static fn(Task $task): mixed => $task->await(), $tasks), count($peer->calls)];
    })));

    expect($seen)->toBe([['closed', 'closed', 'closed'], 1]);
})->with(Backends::runners());

/** @return array<mixed> */
function resolvedReal(Closure $lookups): array
{
    try {
        return $lookups();
    } catch (Unusable $unusable) {
        return [$unusable->method ? 'no method' : 'unusable' => $unusable->getMessage()];
    }
}

/** @return array{string, int, ?bool, list<string|int>, ?string} */
function resolvedShown(Outcome $outcome): array
{
    $seen = resolvedSeen($outcome);

    return [$seen[0], $seen[1], $seen[4], $seen[5], $outcome->failure?->getMessage()];
}

it('asks this machine\'s systemd-resolved for the addresses of localhost and of a name under invalid, and for the names of 127.0.0.1', function (Closure $run): void {
    $path = Platform::current()->resolved;
    $seen = $run(static fn(): array => resolvedReal(static fn(): array => [
        array_map(resolvedShown(...), resolvedTo($path)->addresses('localhost', new Trace())),
        array_map(resolvedShown(...), resolvedTo($path)->addresses('nothing.invalid', new Trace())),
        resolvedShown(resolvedTo($path)->names('127.0.0.1', new Trace())),
    ]));
    $names = $seen[2] ?? [];

    expect(array_slice($seen, 0, 2))->toBe([
        [['localhost', 1, true, ['127.0.0.1'], null], ['localhost', 28, true, ['::1'], null]],
        [['nothing.invalid', 1, false, [], null], ['nothing.invalid', 28, false, [], null]],
    ])->and(is_array($names) && ($names[0] ?? null) === '1.0.0.127.in-addr.arpa' && ($names[3] ?? []) !== [] && array_key_exists(4, $names) && $names[4] === null ? 'a record' : $names)->toBe('a record');
})->with(Backends::runners())->skip(PHP_OS_FAMILY !== 'Linux' || !file_exists(Platform::current()->resolved), 'needs Linux and the socket of systemd-resolved');

it('asks this machine\'s systemd-resolved for the A records of localhost with ResolveRecord', function (Closure $run): void {
    $path = Platform::current()->resolved;
    $seen = $run(static fn(): array => resolvedReal(static fn(): array => resolvedShown(resolvedTo($path)->records('localhost', 1, new Trace()))));

    if (isset($seen['no method'])) {
        $this->markTestSkipped('the service has no ResolveRecord');
    }

    expect(array_key_exists(4, $seen) ? [$seen[0], $seen[1], $seen[4]] : $seen)->toBe(['localhost', 1, null]);
})->with(Backends::runners())->skip(PHP_OS_FAMILY !== 'Linux' || !file_exists(Platform::current()->resolved), 'needs Linux and the socket of systemd-resolved');
