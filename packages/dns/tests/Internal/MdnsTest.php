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
use PsrComponents\Dns\Internal\Mdns;
use PsrComponents\Dns\Internal\Outcome;
use PsrComponents\Dns\Internal\Platform;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Internal\Trace;
use PsrComponents\Dns\Internal\Unusable;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Mx;
use PsrComponents\Dns\Record\Ptr;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;
use PsrComponents\Dns\Tests\Support\Machine;
use PsrComponents\Dns\Tests\Support\MdnsPeer;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

function mdnsTo(MdnsPeer|string $peer, float $serverTimeout = 5.0, ?Reports $reports = null): Mdns
{
    return new Mdns($peer instanceof MdnsPeer ? $peer->path : $peer, static fn(): float => $serverTimeout, $reports ?? new Reports());
}

function mdnsGate(): object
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
            return fn(array $request): Closure => function (Connection $connection) use ($request): void {
                if (!$this->released) {
                    $this->opened->wait();
                }

                $connection->write(MdnsPeer::code(0) . MdnsPeer::reply(68, 0x2, 0, 0, rtrim($request['name'], '.') . '.', 1, (string) inet_pton('192.0.2.1'), 60));
            };
        }

        public function release(): void
        {
            $this->released = true;
            $this->opened->wakeAll();
        }
    };
}

function mdnsWrap(int $operation, string $body): string
{
    return pack('NNNN', 1, strlen($body), 0, $operation) . str_repeat("\0", 8) . pack('N', 0) . $body;
}

/** @return array{string, int, ?Source, ?string, ?bool, list<string|int>, ?string} */
function mdnsSeen(Outcome $outcome): array
{
    return [$outcome->name, $outcome->type, $outcome->source, $outcome->server, $outcome->exists, array_map(static fn(RecordInterface $record): string|int => match (true) {
        $record instanceof A, $record instanceof Aaaa => $record->address,
        $record instanceof Mx => $record->preference . ' ' . $record->exchange,
        $record instanceof Ptr => $record->host,
        default => $record->type,
    }, $outcome->records), $outcome->failure === null ? null : $outcome->failure::class];
}

function mdnsEnded(MdnsPeer $peer): int
{
    for ($waited = 0; $peer->ended < 1 && $waited < 1_000; ++$waited) {
        Task::sleep(0.001);
    }

    return $peer->ended;
}

/** @return array{string, string, bool}|null */
function mdnsUnusable(Closure $lookup): ?array
{
    try {
        $lookup();
    } catch (Unusable $unusable) {
        return [$unusable->service, $unusable->reason, $unusable->method];
    }

    return null;
}

it('asks for both families with negative answers and reads until each has answered', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [
            MdnsPeer::code(0),
            MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 300),
            MdnsPeer::reply(72, 0x2, 0, -65554, 'example.com.', 1, '', 60),
        ],
        static function (MdnsPeer $peer): array {
            [$a, $aaaa] = new Mdns($peer->path, static fn(): float => 5.0, new Reports())->addresses('example.com', new Trace());
            $record = $aaaa->records[0];

            return [$peer->requests, [$a->records, $a->exists, $a->failure], [$record instanceof Aaaa ? $record->address : null, $record->name, $record->ttl, $aaaa->exists, $aaaa->source, $aaaa->server === $peer->path]];
        },
    ));

    expect($seen)->toBe([
        [['op' => 15, 'flags' => 0x1000, 'ifindex' => 0, 'protocol' => 3, 'name' => 'example.com', 'type' => null]],
        [[], null, null],
        ['2001:db8::1', 'example.com', 300, true, Source::System, true],
    ]);
})->with(Backends::runners());

it('sends an address request with the name as given and a record request with the name fully qualified, as exactly the bytes of the protocol', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply($request['op'] === 15 ? 72 : 68, 0x2, 0, -65554, 'example.com.', $request['type'] ?? 1, '', 60), MdnsPeer::reply(72, 0x2, 0, -65554, 'example.com.', 28, '', 60)],
        static function (MdnsPeer $peer): array {
            mdnsTo($peer)->addresses('example.com', new Trace());
            mdnsTo($peer)->records('example.com', 15, new Trace());
            mdnsTo($peer)->records('.', 2, new Trace());

            return $peer->received;
        },
    ));

    expect($seen)->toBe([
        pack('NNNN', 1, 24, 0, 15) . str_repeat("\0", 8) . pack('N', 0) . pack('NNN', 0x1000, 0, 3) . "example.com\0",
        pack('NNNN', 1, 25, 0, 8) . str_repeat("\0", 8) . pack('N', 0) . pack('NN', 0x1000, 0) . "example.com.\0" . pack('nn', 15, 1),
        pack('NNNN', 1, 14, 0, 8) . str_repeat("\0", 8) . pack('N', 0) . pack('NN', 0x1000, 0) . ".\0" . pack('nn', 2, 1),
    ]);
})->with(Backends::runners());

it('keeps reading when the two families arrive in two batches, IPv6 first and IPv4 100 ms later within a serverTimeout of 5 s', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): Closure => static function (Connection $connection): void {
            $connection->write(MdnsPeer::code(0) . MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60));
            new Condition()->wait(0.1);
            $connection->write(MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60));
        },
        static fn(MdnsPeer $peer): array => array_map(mdnsSeen(...), mdnsTo($peer)->addresses('example.com', new Trace())),
    ));

    expect($seen)->toBe([
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), true, ['192.0.2.1'], null],
        ['example.com', 28, Source::System, Machine::path('mdns.sock'), true, ['2001:db8::1'], null],
    ]);
})->with(Backends::runners());

it('lets IPv6 go 50 ms after a positive IPv4 reply while IPv6 stays silent, well inside a serverTimeout of 5 s, with no failure, event or try for it, and ends the request', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $trace = new Trace();
    [$outcomes, $elapsed, $ended] = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60)],
        static function (MdnsPeer $peer) use ($events, $trace): array {
            $began = hrtime(true);
            $outcomes = mdnsTo($peer, reports: new Reports(events: $events))->addresses('example.com', $trace);
            $elapsed = (hrtime(true) - $began) / 1_000_000_000;

            return [array_map(mdnsSeen(...), $outcomes), $elapsed, mdnsEnded($peer)];
        },
    ));

    expect($outcomes)->toBe([
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), true, ['192.0.2.1'], null],
        ['example.com', 28, null, null, null, [], null],
    ])->and($elapsed)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(0.5)
        ->and($ended)->toBe(1)
        ->and(array_map(static fn(object $event): string => $event::class, $events->dispatched()))->toBe([QuestionAnswered::class])
        ->and($trace->tries())->toBe([]);
})->with(Backends::runners());

it('waits for IPv6 again once the IPv4 address that would start the 50 ms is withdrawn, here IPv6 100 ms later within a serverTimeout of 5 s', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): Closure => static function (Connection $connection): void {
            $connection->write(MdnsPeer::code(0) . MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60));
            $connection->write(MdnsPeer::reply(72, 0x0, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60));
            new Condition()->wait(0.1);
            $connection->write(MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60));
        },
        static fn(MdnsPeer $peer): array => array_map(mdnsSeen(...), mdnsTo($peer)->addresses('example.com', new Trace())),
    ));

    expect(array_column($seen, 5))->toBe([[], ['2001:db8::1']]);
})->with(Backends::runners());

it('waits for IPv6 again once the IPv4 address that started the 50 ms is withdrawn in a later read, here IPv6 300 ms after the address within a serverTimeout of 5 s', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): Closure => static function (Connection $connection): void {
            $connection->write(MdnsPeer::code(0) . MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60));
            Task::sleep(0.001);
            $connection->write(MdnsPeer::reply(72, 0x0, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60));
            Task::sleep(0.3);
            $connection->write(MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60));
        },
        static fn(MdnsPeer $peer): array => array_map(mdnsSeen(...), mdnsTo($peer)->addresses('example.com', new Trace())),
    ));

    expect(array_column($seen, 5))->toBe([[], ['2001:db8::1']])->and(array_column($seen, 6))->toBe([null, null]);
})->with(Backends::runners());

it('lets IPv6 go 50 ms after the first positive IPv4 reply, not after the last, while IPv4 replies keep coming 10 ms apart for 1 s and IPv6 stays silent', function (Closure $run): void {
    [$outcomes, $elapsed] = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): Closure => static function (Connection $connection): void {
            $connection->write(MdnsPeer::code(0) . MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60));

            for ($at = 2; $at <= 100; ++$at) {
                Task::sleep(0.01);
                $connection->write(MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 1, pack('N', 0xC000_0200 + $at), 60));
            }
        },
        static function (MdnsPeer $peer): array {
            $began = hrtime(true);
            $outcomes = mdnsTo($peer)->addresses('example.com', new Trace());

            return [array_map(mdnsSeen(...), $outcomes), (hrtime(true) - $began) / 1_000_000_000];
        },
    ));

    expect($outcomes[0][5][0])->toBe('192.0.2.1')
        ->and($outcomes[1])->toBe(['example.com', 28, null, null, null, [], null])
        ->and($elapsed)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(0.5);
})->with(Backends::runners());

it('keeps reading while a reply says more are coming, after both families have answered, here 100 ms apart within a serverTimeout of 5 s', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): Closure => static function (Connection $connection): void {
            $connection->write(MdnsPeer::code(0) . MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60) . MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60));
            new Condition()->wait(0.1);
            $connection->write(MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.2'), 60));
        },
        static fn(MdnsPeer $peer): array => array_map(mdnsSeen(...), mdnsTo($peer)->addresses('example.com', new Trace())),
    ));

    expect(array_column($seen, 5))->toBe([['192.0.2.1', '192.0.2.2'], ['2001:db8::1']]);
})->with(Backends::runners());

it('reads a code and replies that arrive in pieces, here 50 ms apart within a serverTimeout of 5 s', function (Closure $run): void {
    $bytes = MdnsPeer::code(0) . MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60) . MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60);
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): Closure => static function (Connection $connection) use ($bytes): void {
            foreach ([[0, 2], [2, 12], [14, 30], [44, null]] as [$from, $length]) {
                $connection->write(substr($bytes, $from, $length));
                new Condition()->wait(0.05);
            }
        },
        static fn(MdnsPeer $peer): array => array_column(array_map(mdnsSeen(...), mdnsTo($peer)->addresses('example.com', new Trace())), 5),
    ));

    expect($seen)->toBe([['192.0.2.1'], ['2001:db8::1']]);
})->with(Backends::runners());

it('gives every address of a family, under the name each reply carries without its last dot, with a TTL over 2^31 - 1 read as 0', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [
            MdnsPeer::code(0),
            MdnsPeer::reply(72, 0x3, 0, 0, 'www.example.com.', 1, (string) inet_pton('192.0.2.1'), 60),
            MdnsPeer::reply(72, 0x3, 0, 0, 'www.example.com.', 1, (string) inet_pton('192.0.2.2'), 0x8000_0000),
            MdnsPeer::reply(72, 0x3, 0, 0, 'www.example.com.', 28, (string) inet_pton('2001:db8::1'), 60),
            MdnsPeer::reply(72, 0x2, 0, 0, 'www.example.com.', 28, (string) inet_pton('2001:db8::2'), 0x7FFF_FFFF),
        ],
        static function (MdnsPeer $peer): array {
            [$a, $aaaa] = mdnsTo($peer)->addresses('example.com.', new Trace());

            return [mdnsSeen($a), mdnsSeen($aaaa), array_map(static fn(RecordInterface $record): array => [$record->name, $record->ttl], [...$a->records, ...$aaaa->records])];
        },
    ));

    expect($seen)->toBe([
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), true, ['192.0.2.1', '192.0.2.2'], null],
        ['example.com', 28, Source::System, Machine::path('mdns.sock'), true, ['2001:db8::1', '2001:db8::2'], null],
        [['www.example.com', 60], ['www.example.com', 0], ['www.example.com', 60], ['www.example.com', 0x7FFF_FFFF]],
    ]);
})->with(Backends::runners());

it('gives a link-local IPv6 address the interface index of its reply as its zone, one the sockets and Config accept, and no other address one', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [
            MdnsPeer::code(0),
            MdnsPeer::reply(72, 0x3, 4, 0, 'printer.local.', 28, (string) inet_pton('fe80::1'), 120),
            MdnsPeer::reply(72, 0x3, 4, 0, 'printer.local.', 28, (string) inet_pton('febf::2'), 120),
            MdnsPeer::reply(72, 0x3, 0, 0, 'printer.local.', 28, (string) inet_pton('fe80::3'), 120),
            MdnsPeer::reply(72, 0x3, -1, 0, 'printer.local.', 28, (string) inet_pton('fe80::4'), 120),
            MdnsPeer::reply(72, 0x3, 4, 0, 'printer.local.', 28, (string) inet_pton('fec0::5'), 120),
            MdnsPeer::reply(72, 0x3, 4, 0, 'printer.local.', 28, (string) inet_pton('2001:db8::6'), 120),
            MdnsPeer::reply(72, 0x2, 4, 0, 'printer.local.', 1, (string) inet_pton('169.254.1.7'), 120),
        ],
        static function (MdnsPeer $peer): array {
            [$a, $aaaa] = mdnsTo($peer)->addresses('printer.local', new Trace());
            $addresses = array_column([mdnsSeen($a), mdnsSeen($aaaa)], 5);

            return [$addresses, Config::ip('fe80::1%4'), Config::canonical('fe80::1%4'), $aaaa->records[0]->data === inet_pton('fe80::1')];
        },
    ));

    expect($seen)->toBe([
        [['169.254.1.7'], ['fe80::1%4', 'febf::2%4', 'fe80::3', 'fe80::4', 'fec0::5', '2001:db8::6']],
        true,
        'fe80::1%4',
        true,
    ]);
})->with(Backends::runners());

it('asks a record request for exactly the type and skips the aliases on the way to the records of that type', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [
            MdnsPeer::code(0),
            MdnsPeer::reply(68, 0x3, 0, 0, 'example.com.', 5, "\4mail\7example\3net\0", 300),
            MdnsPeer::reply(68, 0x3, 0, 0, 'mail.example.net.', 15, "\0\x0a\2mx\7example\3net\0", 300),
            MdnsPeer::reply(68, 0x2, 0, 0, 'mail.example.net.', 15, "\0\x14\3mx2\7example\3net\0", 300),
        ],
        static function (MdnsPeer $peer): array {
            $outcome = mdnsTo($peer)->records('example.com', 15, new Trace());

            return [$peer->requests, mdnsSeen($outcome), array_map(static fn(RecordInterface $record): string => $record->name, $outcome->records)];
        },
    ));

    expect($seen)->toBe([
        [['op' => 8, 'flags' => 0x1000, 'ifindex' => 0, 'protocol' => null, 'name' => 'example.com.', 'type' => 15]],
        ['example.com', 15, Source::System, Machine::path('mdns.sock'), true, ['10 mx.example.net', '20 mx2.example.net'], null],
        ['mail.example.net', 'mail.example.net'],
    ]);
})->with(Backends::runners());

it('takes every reply of the batch as the answer to a record request for type ANY, each record of its own type', function (Closure $run, array $answer, array $expected): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), ...$answer],
        static function (MdnsPeer $peer): array {
            $outcome = mdnsTo($peer)->records('example.com', 255, new Trace());

            $seen = mdnsSeen($outcome);
            unset($seen[3]);

            return [[$outcome->server === $peer->path, ...array_values($seen)], array_map(static fn(RecordInterface $record): int => $record->type, $outcome->records), $peer->requests[0]['type'] ?? null];
        },
    ));

    expect($seen)->toBe($expected);
})->with(Backends::runners())->with([
    'records of three types' => [[
        MdnsPeer::reply(68, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60),
        MdnsPeer::reply(68, 0x3, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60),
        MdnsPeer::reply(68, 0x2, 0, 0, 'example.com.', 15, "\0\x0a\2mx\7example\3com\0", 60),
    ], [[true, 'example.com', 255, Source::System, true, ['192.0.2.1', '2001:db8::1', '10 mx.example.com'], null], [1, 28, 15], 255]],
    'nothing of type ANY' => [[MdnsPeer::reply(68, 0x2, 0, -65554, 'example.com.', 255, '', 60)], [[true, 'example.com', 255, Source::System, null, [], null], [], 255]],
    'nothing of three types' => [[
        MdnsPeer::reply(68, 0x3, 0, -65554, 'example.com.', 28, '', 60),
        MdnsPeer::reply(68, 0x3, 0, -65554, 'example.com.', 1, '', 60),
        MdnsPeer::reply(68, 0x2, 0, -65554, 'example.com.', 15, '', 60),
    ], [[true, 'example.com', 255, Source::System, null, [], null], [], 255]],
]);

it('answers a record request with no records, no failure and exists null on a reply that says there is nothing of that type', function (Closure $run, int $error): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(68, 0x2, 0, $error, 'example.com.', 16, '', 60)],
        static fn(MdnsPeer $peer): array => mdnsSeen(mdnsTo($peer)->records('example.com', 16, new Trace())),
    ));

    expect($seen)->toBe(['example.com', 16, Source::System, Machine::path('mdns.sock'), null, [], null]);
})->with(Backends::runners())->with(['no such record' => -65554, 'no such name' => -65538]);

it('asks for the PTR records of the reverse name of an address', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(68, 0x2, 0, 0, '1.2.0.192.in-addr.arpa.', 12, "\4host\7example\0", 3600)],
        static fn(MdnsPeer $peer): array => [mdnsSeen(mdnsTo($peer)->names('192.0.2.1', new Trace())), $peer->requests],
    ));

    expect($seen)->toBe([
        ['1.2.0.192.in-addr.arpa', 12, Source::System, Machine::path('mdns.sock'), true, ['host.example'], null],
        [['op' => 8, 'flags' => 0x1000, 'ifindex' => 0, 'protocol' => null, 'name' => '1.2.0.192.in-addr.arpa.', 'type' => 12]],
    ]);
})->with(Backends::runners());

it('skips a reply of a class other than IN and an address reply of a type other than A or AAAA', function (Closure $run): void {
    $chaos = MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.9'), 60);
    $chaos = substr_replace($chaos, pack('n', 3), 28 + 12 + 13 + 2, 2);
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [
            MdnsPeer::code(0),
            $chaos,
            MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 5, "\3www\7example\3com\0", 60),
            MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60),
            MdnsPeer::reply(72, 0x2, 0, -65554, 'example.com.', 28, '', 60),
        ],
        static fn(MdnsPeer $peer): array => array_column(array_map(mdnsSeen(...), mdnsTo($peer)->addresses('example.com', new Trace())), 5),
    ));

    expect($seen)->toBe([['192.0.2.1'], []]);
})->with(Backends::runners());

it('fails a family whose reply carries another error, as an answer of the service, with that error as its try', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(72, 0x3, 0, -65537, 'example.com.', 1, '', 0), MdnsPeer::reply(72, 0x2, 0, -65554, 'example.com.', 28, '', 60)],
        static function (MdnsPeer $peer): array {
            [$a, $aaaa] = mdnsTo($peer)->addresses('example.com', new Trace());

            return [mdnsSeen($a), mdnsSeen($aaaa), $a->failure instanceof LookupFailed ? [$a->failure->name, $a->failure->type, $a->failure->tries] : null];
        },
    ));

    expect($seen)->toBe([
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), null, [], LookupFailed::class],
        ['example.com', 28, Source::System, Machine::path('mdns.sock'), null, [], null],
        ['example.com', 1, [['server' => Machine::path('mdns.sock'), 'outcome' => 'error -65537']]],
    ]);
})->with(Backends::runners());

it('times out every family of a service that accepts and says nothing, or says only that it took the request, after its serverTimeout (one timer of 50 ms, a lower bound), and throws no Unusable', function (Closure $run, ?array $answer): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): ?array => $answer,
        static function (MdnsPeer $peer): array {
            $trace = new Trace();
            $began = hrtime(true);
            [$a, $aaaa] = mdnsTo($peer, 0.05)->addresses('example.com', $trace);
            $waited = (hrtime(true) - $began) / 1e9;
            $failures = array_map(static fn(Outcome $outcome): ?array => $outcome->failure instanceof LookupTimedOut ? [$outcome->failure->name, $outcome->failure->type, $outcome->failure->seconds, $outcome->failure->tries] : null, [$a, $aaaa]);

            return [mdnsSeen($a), mdnsSeen($aaaa), $failures, $trace->tries(), $waited >= 0.05];
        },
    ));
    $tries = [['server' => Machine::path('mdns.sock'), 'outcome' => 'no reply']];

    expect($seen)->toBe([
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), null, [], LookupTimedOut::class],
        ['example.com', 28, Source::System, Machine::path('mdns.sock'), null, [], LookupTimedOut::class],
        [['example.com', 1, 0.05, $tries], ['example.com', 28, 0.05, $tries]],
        $tries,
        true,
    ]);
})->with(Backends::runners())->with(['nothing' => [null], 'only the code' => [[MdnsPeer::code(0)]]]);

it('times out only the family that has had no reply when the serverTimeout passes (one timer of 50 ms)', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60)],
        static fn(MdnsPeer $peer): array => array_map(mdnsSeen(...), mdnsTo($peer, 0.05)->addresses('example.com', new Trace())),
    ));

    expect($seen)->toBe([
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), null, [], LookupTimedOut::class],
        ['example.com', 28, Source::System, Machine::path('mdns.sock'), true, ['2001:db8::1'], null],
    ]);
})->with(Backends::runners());

it('stops reading at the serverTimeout while replies keep coming without a pause (one timer of 100 ms, a lower bound)', function (Closure $run): void {
    $chaos = substr_replace(MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.9'), 60), pack('n', 3), 28 + 12 + 13 + 2, 2);
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): Closure => static function (Connection $connection) use ($chaos): void {
            $connection->write(MdnsPeer::code(0) . MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60));
            $flood = str_repeat($chaos, 1_000);

            while (true) {
                $connection->write($flood);
            }
        },
        static function (MdnsPeer $peer): array {
            $began = hrtime(true);
            $outcomes = array_map(mdnsSeen(...), mdnsTo($peer, 0.1)->addresses('example.com', new Trace()));

            return [array_column($outcomes, 5), array_column($outcomes, 6), (hrtime(true) - $began) / 1e9 >= 0.1];
        },
    ));

    expect($seen)->toBe([[[], ['2001:db8::1']], [LookupTimedOut::class, null], true]);
})->with(Backends::runners());

it('keeps at most 4,096 replies a request and finds the service unusable at one more', function (Closure $run, int $count, ?array $expected): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static function (array $request) use ($count): array {
            $replies = [MdnsPeer::code(0)];

            for ($at = 1; $at <= $count; ++$at) {
                $replies[] = MdnsPeer::reply(68, $at === $count ? 0x2 : 0x3, 0, 0, 'example.com.', 1, pack('N', 0xC000_0200 + $at), 60);
            }

            return [implode('', $replies)];
        },
        static function (MdnsPeer $peer): array {
            $unusable = null;
            $outcome = null;

            try {
                $outcome = mdnsTo($peer)->records('example.com', 1, new Trace());
            } catch (Unusable $failed) {
                $unusable = [$failed->service, $failed->reason];
            }

            return [$outcome === null ? null : count($outcome->records), $unusable];
        },
    ));

    expect($seen)->toBe($expected);
})->with(Backends::runners())->with([
    '4,096' => [4_096, [4_096, null]],
    '4,097' => [4_097, [null, ['mDNSResponder', 'more replies than any answer holds']]],
]);

it('takes at most 1 MiB of record data a request and finds the service unusable at one byte more', function (Closure $run, int $last, ?array $expected): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static function (array $request) use ($last): array {
            $replies = [MdnsPeer::code(0)];

            for ($at = 1; $at <= 16; ++$at) {
                $replies[] = MdnsPeer::reply(68, 0x3, 0, 0, 'example.com.', 99, str_repeat('a', 65_000), 60);
            }

            $replies[] = MdnsPeer::reply(68, 0x2, 0, 0, 'example.com.', 99, str_repeat('b', $last), 60);

            return [implode('', $replies)];
        },
        static function (MdnsPeer $peer): array {
            $unusable = null;
            $outcome = null;

            try {
                $outcome = mdnsTo($peer)->records('example.com', 99, new Trace());
            } catch (Unusable $failed) {
                $unusable = [$failed->service, $failed->reason];
            }

            return [$outcome === null ? null : count($outcome->records), $unusable];
        },
    ));

    expect($seen)->toBe($expected);
})->with(Backends::runners())->with([
    '16 records of 65,000 bytes and one of 8,576, 1 MiB in all' => [8_576, [17, null]],
    '16 records of 65,000 bytes and one of 8,577' => [8_577, [null, ['mDNSResponder', 'more record data than any answer holds']]],
]);

it('puts the owner name of each reply in the form the decoder gives, and fails the family of a reply whose owner is no name', function (Closure $run, string $owner, array $expected): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(68, 0x2, 0, 0, $owner, 1, (string) inet_pton('192.0.2.1'), 60)],
        static function (MdnsPeer $peer): array {
            $outcome = mdnsTo($peer)->records('example.com', 1, new Trace());

            return [array_map(static fn(RecordInterface $record): string => $record->name, $outcome->records), $outcome->failure === null ? null : $outcome->failure::class];
        },
    ));

    expect($seen)->toBe($expected);
})->with(Backends::runners())->with([
    'a carriage return and a line feed' => ["a\r\nb.example.", [['a\\013\\010b.example'], null]],
    'an escaped dot' => ['a\\.b.example.', [['a\\.b.example'], null]],
    'an escaped letter' => ['ex\\097mple.com.', [['example.com'], null]],
    'no trailing dot' => ['example.com', [['example.com'], null]],
    'an empty label' => ['bad..example.', [[], LookupFailed::class]],
]);

it('drops a record a data reply without the add flag withdraws, and keeps the others', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [
            MdnsPeer::code(0),
            MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60),
            MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.2'), 60),
            MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.3'), 60),
            MdnsPeer::reply(72, 0x1, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.2'), 60),
            MdnsPeer::reply(72, 0x1, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60),
            MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::2'), 60),
        ],
        static fn(MdnsPeer $peer): array => array_map(mdnsSeen(...), mdnsTo($peer)->addresses('example.com', new Trace())),
    ));

    expect($seen)->toBe([
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), true, ['192.0.2.1', '192.0.2.3'], null],
        ['example.com', 28, Source::System, Machine::path('mdns.sock'), true, ['2001:db8::2'], null],
    ]);
})->with(Backends::runners());

it('withdraws nothing on a data reply whose owner is no name', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [
            MdnsPeer::code(0),
            MdnsPeer::reply(68, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60),
            MdnsPeer::reply(68, 0x0, 0, 0, 'bad..example.', 1, (string) inet_pton('192.0.2.1'), 60),
        ],
        static fn(MdnsPeer $peer): array => mdnsSeen(mdnsTo($peer)->records('example.com', 1, new Trace())),
    ));

    expect($seen[5])->toBe(['192.0.2.1']);
})->with(Backends::runners());

it('drops a record a data reply withdraws under its owner name in other letters', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [
            MdnsPeer::code(0),
            MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60),
            MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.2'), 60),
            MdnsPeer::reply(72, 0x1, 0, 0, 'EXAMPLE.Com.', 1, (string) inet_pton('192.0.2.2'), 60),
            MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60),
        ],
        static fn(MdnsPeer $peer): array => array_map(mdnsSeen(...), mdnsTo($peer)->addresses('example.com', new Trace())),
    ));

    expect($seen[0][5] ?? null)->toBe(['192.0.2.1']);
})->with(Backends::runners());

it('reports each outcome with the system as its source and the socket as its server', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60), MdnsPeer::reply(72, 0x2, 0, -65537, 'example.com.', 28, '', 60)],
        static fn(MdnsPeer $peer): array => mdnsTo($peer, reports: new Reports(events: $events))->addresses('example.com', new Trace()),
    ));

    expect(array_map(static fn(object $event): array => $event instanceof QuestionAnswered || $event instanceof QuestionFailed ? [$event::class, $event->name, $event->type, $event->source, $event->server] : [], $events->dispatched()))->toBe([
        [QuestionAnswered::class, 'example.com', 1, Source::System, Machine::path('mdns.sock')],
        [QuestionFailed::class, 'example.com', 28, Source::System, Machine::path('mdns.sock')],
    ]);
})->with(Backends::runners());

it('marks the try cut off and lets the cancellation through when the caller\'s scope ends first (50 ms against a serverTimeout of 5 s)', function (Closure $run): void {
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): ?array => null,
        static function (MdnsPeer $peer): array {
            $trace = new Trace();

            try {
                Scope::open(static fn(): array => mdnsTo($peer)->addresses('example.com', $trace), timeout: 0.05);
            } catch (TimedOut $timedOut) {
                return [$timedOut->seconds, $trace->tries()];
            }

            return [];
        },
    ));

    expect($seen)->toBe([0.05, [['server' => Machine::path('mdns.sock'), 'outcome' => 'cut off']]]);
})->with(Backends::runners());

it('ends a request in flight with ResolverClosed once another task closes, without waiting for its serverTimeout of 60 s, and refuses every request after, however often close() is called', function (Closure $run): void {
    $seen = $run(static function (): array {
        $arrived = new Condition();

        return MdnsPeer::serve(
            static function (array $request) use ($arrived): ?array {
                $arrived->wake();

                return null;
            },
            static fn(MdnsPeer $peer): array => Scope::open(static function (Scope $scope) use ($peer, $arrived): array {
                $mdns = mdnsTo($peer, 60.0);
                $lookup = static function (Closure $call): string {
                    try {
                        $call();

                        return 'answered';
                    } catch (ResolverClosed) {
                        return 'closed';
                    }
                };
                $task = $scope->spawn(static fn(): string => $lookup(static fn(): array => $mdns->addresses('example.com', new Trace())));

                if ($peer->requests === []) {
                    $arrived->wait();
                }

                $mdns->close();
                $mdns->close();

                return [
                    $task->await(),
                    $lookup(static fn(): array => $mdns->addresses('example.com', new Trace())),
                    $lookup(static fn(): Outcome => $mdns->records('example.com', 15, new Trace())),
                    $lookup(static fn(): Outcome => $mdns->names('192.0.2.1', new Trace())),
                    count($peer->requests),
                ];
            }),
        );
    });

    expect($seen)->toBe(['closed', 'closed', 'closed', 'closed', 1]);
})->with(Backends::runners());

it('holds no more requests to the service at once than its limit through a 50 ms window, twice the 25 ms a macOS runner wakes late, and answers every one once released', function (Closure $run, ?int $limit, int $asking): void {
    $gate = mdnsGate();
    $held = $limit ?? 32;
    $seen = $run(static fn(): array => MdnsPeer::serve($gate->script(), static function (MdnsPeer $peer) use ($gate, $limit, $held, $asking): array {
        $mdns = $limit === null ? mdnsTo($peer) : new Mdns($peer->path, static fn(): float => 5.0, new Reports(), $limit);

        return Scope::open(static function (Scope $scope) use ($mdns, $peer, $gate, $held, $asking): array {
            $tasks = array_map(static fn(int $number): Task => $scope->spawn(static fn(): int => count($mdns->records("q{$number}.example", 1, new Trace())->records)), range(1, $asking));

            while (count($peer->requests) < $held) {
                Task::sleep(0.001);
            }

            Task::sleep(0.05);
            $during = count($peer->requests);
            $gate->release();

            return [$during, array_sum(array_map(static fn(Task $task): mixed => $task->await(), $tasks)), count($peer->requests)];
        });
    }));

    expect($seen)->toBe([$held, $asking, $asking]);
})->with(Backends::runners())->with([
    'a limit of 2 handed in, five requests' => [2, 5],
    'the default of 32, thirty-three requests' => [null, 33],
]);

it('ends with ResolverClosed every request that waits its turn when close() arrives, and sends none of them', function (Closure $run): void {
    $gate = mdnsGate();
    $seen = $run(static fn(): array => MdnsPeer::serve($gate->script(), static fn(MdnsPeer $peer): array => Scope::open(static function (Scope $scope) use ($peer): array {
        $mdns = new Mdns($peer->path, static fn(): float => 60.0, new Reports(), 1);
        $tasks = array_map(static fn(int $number): Task => $scope->spawn(static function () use ($mdns, $number): string {
            try {
                $mdns->records("q{$number}.example", 1, new Trace());

                return 'answered';
            } catch (ResolverClosed) {
                return 'closed';
            }
        }), range(1, 3));

        while ($peer->requests === []) {
            Task::sleep(0.001);
        }

        $mdns->close();

        return [array_map(static fn(Task $task): mixed => $task->await(), $tasks), count($peer->requests)];
    })));

    expect($seen)->toBe([['closed', 'closed', 'closed'], 1]);
})->with(Backends::runners());

it('finds the service unusable when nothing listens on its path, or the path is one the sockets refuse', function (Closure $run, string $file): void {
    $path = Machine::path($file);
    $seen = $run(static fn(): ?array => mdnsUnusable(static fn(): array => mdnsTo($path)->addresses('example.com', new Trace())));

    expect($seen)->not->toBeNull()
        ->and($seen[0] ?? null)->toBe('mDNSResponder')
        ->and($seen[1] ?? '')->toStartWith('its socket at ' . $path . ' failed: ')
        ->and($seen[2] ?? null)->toBeFalse();
})->with(Backends::runners())->with(['nothing listens' => 'none.sock', 'over 103 bytes' => str_repeat('a', 104)]);

it('finds the service unusable when it answers outside its protocol, and reports nothing', function (Closure $run, Closure $answer, string $reason): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => MdnsPeer::serve(
        $answer,
        static fn(MdnsPeer $peer): array => [
            mdnsUnusable(static fn(): array => mdnsTo($peer, reports: new Reports(events: $events))->addresses('example.com', new Trace())),
            mdnsUnusable(static fn(): Outcome => mdnsTo($peer, reports: new Reports(events: $events))->records('example.com', 1, new Trace())),
        ],
    ));

    expect($seen)->toBe([['mDNSResponder', $reason, false], ['mDNSResponder', $reason, false]])
        ->and($events->dispatched())->toBe([]);
})->with(Backends::runners())->with([
    'a code that is not 0' => [static fn(array $request): array => [MdnsPeer::code(-65540)], 'it refused the request with error -65540'],
    'an end before the code' => [static fn(array $request): Closure => static function (Connection $connection): void {
        $connection->close();
    }, 'it ended the connection before the request was done'],
    'an end after the code' => [static fn(array $request): Closure => static function (Connection $connection): void {
        $connection->write(MdnsPeer::code(0));
        $connection->close();
    }, 'it ended the connection before the request was done'],
    'a header of version 2' => [static fn(array $request): array => [MdnsPeer::code(0), substr_replace(MdnsPeer::reply($request['op'] === 15 ? 72 : 68, 0x2, 0, 0, 'example.com.', 1, "\x7f\0\0\1", 60), pack('N', 2), 0, 4)], 'a reply has version 2, not 1'],
    'another operation than the reply expected' => [static fn(array $request): array => [MdnsPeer::code(0), MdnsPeer::reply($request['op'] === 15 ? 68 : 72, 0x2, 0, 0, 'example.com.', 1, "\x7f\0\0\1", 60)], 'a reply has another operation than the request it answers'],
    'a length of 66,001' => [static fn(array $request): array => [MdnsPeer::code(0), pack('NNNN', 1, 66_001, 0, $request['op'] === 15 ? 72 : 68) . str_repeat("\0", 12)], 'a reply is 66001 bytes long, over 66000'],
    'a data length past the body' => [static fn(array $request): array => [MdnsPeer::code(0), mdnsWrap($request['op'] === 15 ? 72 : 68, pack('NNN', 2, 0, 0) . "example.com.\0" . pack('nnn', 1, 1, 9) . "\x7f\0\0\1" . pack('N', 60))], 'a reply does not hold what its lengths say'],
]);

it('fails the family of a record its data does not hold, as an answer the zone gave, while the other family still answers', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => MdnsPeer::serve(
        static fn(array $request): array => $request['op'] === 15
            ? [
                MdnsPeer::code(0),
                MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, "\x7f\0\0\1\0", 60),
                MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, (string) inet_pton('192.0.2.1'), 60),
                MdnsPeer::reply(72, 0x3, 0, 0, 'example.com.', 1, "\x7f\0", 60),
                MdnsPeer::reply(72, 0x2, 0, 0, 'example.com.', 28, (string) inet_pton('2001:db8::1'), 60),
            ]
            : [MdnsPeer::code(0), MdnsPeer::reply(68, 0x2, 0, 0, 'example.com.', 1, "\x7f\0\0\1\0", 60)],
        static function (MdnsPeer $peer) use ($events): array {
            $mdns = mdnsTo($peer, reports: new Reports(events: $events));
            [$a, $aaaa] = $mdns->addresses('example.com', new Trace());
            $record = $mdns->records('example.com', 1, new Trace());

            return [
                mdnsSeen($a),
                mdnsSeen($aaaa),
                mdnsSeen($record),
                array_map(static fn(Outcome $outcome): ?array => $outcome->failure instanceof LookupFailed ? $outcome->failure->tries : null, [$a, $aaaa, $record]),
                array_map(static fn(object $event): string => $event::class, $events->dispatched()),
            ];
        },
    ));
    $tries = [['server' => Machine::path('mdns.sock'), 'outcome' => 'malformed reply']];

    expect($seen)->toBe([
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), null, [], LookupFailed::class],
        ['example.com', 28, Source::System, Machine::path('mdns.sock'), true, ['2001:db8::1'], null],
        ['example.com', 1, Source::System, Machine::path('mdns.sock'), null, [], LookupFailed::class],
        [$tries, null, $tries],
        [QuestionFailed::class, QuestionAnswered::class, QuestionFailed::class],
    ]);
})->with(Backends::runners());

it('finds a reply unusable whatever length of its body falls short', function (Closure $run, string $body): void {
    $seen = $run(static fn(): ?array => MdnsPeer::serve(
        static fn(array $request): array => [MdnsPeer::code(0), mdnsWrap(68, $body)],
        static fn(MdnsPeer $peer): ?array => mdnsUnusable(static fn(): Outcome => mdnsTo($peer)->records('example.com', 1, new Trace())),
    ));

    expect($seen)->toBe(['mDNSResponder', 'a reply does not hold what its lengths say', false]);
})->with(Backends::runners())->with([
    'shorter than its three numbers' => pack('NN', 2, 0),
    'a name with no end' => pack('NNN', 2, 0, 0) . 'example.com.',
    'no type, class and length' => pack('NNN', 2, 0, 0) . "example.com.\0" . pack('nn', 1, 1),
    'no TTL' => pack('NNN', 2, 0, 0) . "example.com.\0" . pack('nnn', 1, 1, 4) . "\x7f\0\0\1" . pack('n', 60),
]);

it('asks this Mac\'s own mDNSResponder for localhost and for a name under invalid', function (Closure $run): void {
    $path = Platform::current()->mdns;
    $seen = $run(static fn(): array => [
        array_map(mdnsSeen(...), mdnsTo($path)->addresses('localhost', new Trace())),
        array_map(mdnsSeen(...), mdnsTo($path)->addresses('nothing.invalid', new Trace())),
    ]);

    expect($seen)->toBe([
        [['localhost', 1, Source::System, $path, true, ['127.0.0.1'], null], ['localhost', 28, Source::System, $path, true, ['::1'], null]],
        [['nothing.invalid', 1, Source::System, $path, null, [], null], ['nothing.invalid', 28, Source::System, $path, null, [], null]],
    ]);
})->with(Backends::runners())->skip(PHP_OS_FAMILY !== 'Darwin' || !file_exists(Platform::current()->mdns), 'needs macOS and its mDNSResponder socket');

it('asks this Mac\'s own mDNSResponder for every record of localhost and of a name under invalid, with type ANY', function (Closure $run): void {
    $path = Platform::current()->mdns;
    $seen = $run(static function () use ($path): array {
        $seen = [];

        foreach (['localhost', 'nothing.invalid'] as $name) {
            $outcome = mdnsTo($path)->records($name, 255, new Trace());
            $records = array_map(static fn(RecordInterface $record): string => $record->type . ' ' . ($record instanceof A || $record instanceof Aaaa ? $record->address : bin2hex($record->data)), $outcome->records);
            sort($records);
            $seen[] = [$outcome->exists, $outcome->failure, $records];
        }

        return $seen;
    });

    expect($seen)->toBe([[true, null, ['1 127.0.0.1', '28 ::1']], [null, null, []]]);
})->with(Backends::runners())->skip(PHP_OS_FAMILY !== 'Darwin' || !file_exists(Platform::current()->mdns), 'needs macOS and its mDNSResponder socket');
