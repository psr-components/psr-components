<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Dns\Internal\Backend;
use PsrComponents\Dns\Internal\Mdns;
use PsrComponents\Dns\Internal\Outcome;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Internal\ResolvConf;
use PsrComponents\Dns\Internal\Resolved;
use PsrComponents\Dns\Internal\System;
use PsrComponents\Dns\Internal\Trace;
use PsrComponents\Dns\Source;
use PsrComponents\Dns\Tests\Support\Machine;
use PsrComponents\Dns\Tests\Support\MdnsPeer;
use PsrComponents\Dns\Tests\Support\ResolvedPeer;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\Logged;

function systemOwn(): Backend
{
    return new class implements Backend {
        /** @var list<string> */
        public array $asked = [];

        public int $made = 0;

        public int $closed = 0;

        #[Override]
        public function addresses(string $name, Trace $trace): array
        {
            $this->asked[] = 'addresses ' . $name;

            return [new Outcome($name, 1, Source::Server), new Outcome($name, 28, Source::Server)];
        }

        #[Override]
        public function records(string $name, int $type, Trace $trace): Outcome
        {
            $this->asked[] = 'records ' . $name;

            return new Outcome($name, $type, Source::Server);
        }

        #[Override]
        public function names(string $address, Trace $trace): Outcome
        {
            $this->asked[] = 'names ' . $address;

            return new Outcome($address, 12, Source::Server);
        }

        #[Override]
        public function close(): void
        {
            ++$this->closed;
        }
    };
}

function systemOver(Mdns|Resolved $service, Backend $own, FakeClock $clock, FakeLogger $logger): System
{
    return new System($service, static function () use ($own): Backend {
        ++$own->made;

        return $own;
    }, $clock, new Reports($logger));
}

/** @return list<array<string, mixed>> */
function systemNoticed(FakeLogger $logger): array
{
    return array_values(array_map(static fn(Logged $logged): array => $logged->context, array_filter($logger->logged(), static fn(Logged $logged): bool => $logged->level === LogLevel::Notice)));
}

function systemTogether(): Closure
{
    $both = new Condition();
    $state = new stdClass();
    $state->count = 0;

    return static function () use ($both, $state): void {
        if (++$state->count === 1) {
            $both->wait(2);
        } else {
            $both->wakeAll();
        }
    };
}

it('reads timeout and attempts from resolv.conf', function (): void {
    $config = ResolvConf::watched(Machine::make(resolvConf: "nameserver 192.0.2.53\noptions timeout:3 attempts:4\n"), null, null, new FakeClock())->get();

    expect([$config->servers, $config->timeout, $config->attempts])->toBe([[['192.0.2.53', 53]], 3.0, 4]);
});

it('falls back to the loopback servers on the port of the platform, 5 s and 2 attempts without resolv.conf', function (): void {
    $config = ResolvConf::watched(Machine::make(port: 5353), null, null, new FakeClock())->get();

    expect([$config->servers, $config->timeout, $config->attempts])->toBe([[['127.0.0.1', 5353], ['::1', 5353]], 5.0, 2]);
});

it('lets the arguments win over resolv.conf and reads the environment of the platform', function (): void {
    $config = ResolvConf::watched(Machine::make(resolvConf: "nameserver 192.0.2.53\noptions timeout:3 attempts:4\n", environment: ['RES_OPTIONS' => 'ndots:3']), 0.05, 1, new FakeClock())->get();

    expect([$config->timeout, $config->attempts, $config->ndots])->toBe([0.05, 1, 3]);
});

it('logs one notice when lookups in flight together find the service unusable, and answers each from the client behind it', function (Closure $run): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $logger = new FakeLogger();
    $own = systemOwn();
    $seen = $run(static function () use ($clock, $logger, $own): array {
        $together = systemTogether();

        return MdnsPeer::serve(static fn(array $request): Closure => static function (Connection $connection) use ($together): void {
            $together();
            $connection->write(MdnsPeer::code(-65540));
        }, static function (MdnsPeer $peer) use ($clock, $logger, $own): array {
            $system = systemOver(new Mdns($peer->path, static fn(): float => 5.0, new Reports()), $own, $clock, $logger);
            Scope::all([
                static fn(): Outcome => $system->records('one.example', 1, new Trace()),
                static fn(): Outcome => $system->records('two.example', 1, new Trace()),
            ]);

            return [count($peer->requests), $own->made];
        });
    });

    sort($own->asked);

    expect($seen)->toBe([2, 1])
        ->and($own->asked)->toBe(['records one.example', 'records two.example'])
        ->and(array_column(systemNoticed($logger), 'seconds'))->toBe([30]);
})->with(Backends::runners());

it('logs one notice when queries in flight together find systemd-resolved without ResolveRecord', function (Closure $run): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $logger = new FakeLogger();
    $own = systemOwn();
    $seen = $run(static function () use ($clock, $logger, $own): array {
        $together = systemTogether();

        return ResolvedPeer::serve(static function (string $method, array $parameters) use ($together): array {
            $together();

            return ['error' => 'org.varlink.service.MethodNotFound', 'parameters' => ['method' => $method]];
        }, static function (ResolvedPeer $peer) use ($clock, $logger, $own): array {
            $system = systemOver(new Resolved($peer->path, static fn(): float => 5.0, new Reports()), $own, $clock, $logger);
            Scope::all([
                static fn(): Outcome => $system->records('one.example', 1, new Trace()),
                static fn(): Outcome => $system->records('two.example', 1, new Trace()),
            ]);
            $system->records('three.example', 1, new Trace());

            return [count($peer->calls), $own->made];
        });
    });

    sort($own->asked);

    expect($seen)->toBe([2, 1])
        ->and($own->asked)->toBe(['records one.example', 'records three.example', 'records two.example'])
        ->and(array_map(array_keys(...), systemNoticed($logger)))->toBe([['service', 'reason']]);
})->with(Backends::runners());

it('leaves alone for 30 s a systemd-resolved without ResolveHostname, as any service it cannot use', function (Closure $run): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $logger = new FakeLogger();
    $own = systemOwn();
    $seen = $run(static fn(): array => ResolvedPeer::serve(
        static fn(string $method, array $parameters): array => ['error' => 'org.varlink.service.MethodNotFound', 'parameters' => ['method' => $method]],
        static function (ResolvedPeer $peer) use ($clock, $logger, $own): array {
            $system = systemOver(new Resolved($peer->path, static fn(): float => 5.0, new Reports()), $own, $clock, $logger);
            $system->addresses('one.example', new Trace());
            $calls = count($peer->calls);
            $system->addresses('two.example', new Trace());
            $system->records('three.example', 1, new Trace());
            $system->names('192.0.2.1', new Trace());
            $during = count($peer->calls);
            $clock->advance(30);
            $system->records('four.example', 1, new Trace());

            return [$calls > 0, $during - $calls, count($peer->calls) - $during];
        },
    ));

    expect($seen)->toBe([true, 0, 1])
        ->and($own->asked)->toBe(['addresses one.example', 'addresses two.example', 'records three.example', 'names 192.0.2.1', 'records four.example'])
        ->and(systemNoticed($logger)[0]['seconds'] ?? null)->toBe(30)
        ->and(count(systemNoticed($logger)))->toBe(2);
})->with(Backends::runners());

it('closes the service and the client behind it, which it makes then if no lookup has, so that nothing cut off at the service reaches an open client', function (bool $asked): void {
    $own = systemOwn();
    $system = systemOver(new Mdns(Machine::path('absent.sock'), static fn(): float => 5.0, new Reports()), $own, new FakeClock(), new FakeLogger());

    if ($asked) {
        $system->records('example.com', 1, new Trace());
    }

    $system->close();

    expect([$own->made, $own->closed])->toBe([1, 1]);
})->with(['never asked' => false, 'asked before' => true]);
