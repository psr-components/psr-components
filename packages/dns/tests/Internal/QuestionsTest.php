<?php

declare(strict_types=1);

use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Dns\Events\QuestionAnswered;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Internal\Cache;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\Internal\Outcome;
use PsrComponents\Dns\Internal\Questions;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Internal\Trace;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;
use PsrComponents\Dns\Tests\Support\Clients;
use PsrComponents\Dns\Tests\Support\NameServer;
use PsrComponents\Dns\Tests\Support\Query;
use PsrComponents\Dns\Tests\Support\Store;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

/** @return list<array{string, int, string}> */
function questionsRecords(Outcome $outcome): array
{
    return array_map(static fn(RecordInterface $record): array => [$record->name, $record->type, $record->data], $outcome->records);
}

function questionsAlias(Query $query, string $target, ?string $owner = null): string
{
    return $query->reply()->record(5, Names::wire($target), name: $owner)->bytes();
}

/** @param Closure(Query): string $answer */
function questionsGate(Closure $answer): object
{
    return new class ($answer) {
        public bool $open = false;

        /** @var list<array{Udp, string, string}> */
        public array $held = [];

        /** @param Closure(Query): string $answer */
        public function __construct(private readonly Closure $answer) {}

        /** @return Closure(Query): (string|Closure) */
        public function script(): Closure
        {
            return function (Query $query): string|Closure {
                $bytes = ($this->answer)($query);

                return $this->open ? $bytes : function (Udp $udp, string $from) use ($bytes): void {
                    $this->held[] = [$udp, $from, $bytes];
                };
            };
        }

        public function release(): void
        {
            $this->open = true;

            foreach ($this->held as [$udp, $from, $bytes]) {
                $udp->send($bytes, $from);
            }

            $this->held = [];
        }
    };
}

it('sends the question again from a waiting task when the task that sent it is cancelled', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => $query->number === 1 ? null : $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports());

            return Scope::open(static function (Scope $scope) use ($questions, $server): array {
                $ask = static fn(string $name): Closure => static fn(): array => array_map(static fn(RecordInterface $record): string => $record->data, $questions->ask($name, 1, new Trace())->records);
                $sender = $scope->spawn($ask('example.com'));
                $waiting = [$scope->spawn($ask('example.com')), $scope->spawn($ask('EXAMPLE.com'))];

                while ($server->asked === []) {
                    Task::sleep(0.001);
                }

                $sender->cancel();

                return [$waiting[0]->await(), $waiting[1]->await(), count($server->asked)];
            });
        },
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], ["\xc0\x00\x02\x01"], 2]);
})->with(Backends::runners());

it('sends a question that four tasks ask at once, in two letter cases, once, and the same name of another type on its own', function (Closure $run): void {
    $gate = questionsGate(static fn(Query $query): string => $query->type === 1 ? $query->reply()->a('192.0.2.1')->bytes() : $query->reply()->aaaa('2001:db8::1')->bytes());
    $seen = $run(static fn(): array => NameServer::serve($gate->script(), static function (NameServer $server) use ($gate): array {
        $questions = new Questions(Clients::to([$server->server]), new Reports());

        return Scope::open(static function (Scope $scope) use ($questions, $server, $gate): array {
            $ask = static fn(string $name, int $type): Closure => static fn(): int => count($questions->ask($name, $type, new Trace())->records);
            $tasks = [
                $scope->spawn($ask('example.com', 1)),
                $scope->spawn($ask('example.com', 1)),
                $scope->spawn($ask('example.com', 1)),
                $scope->spawn($ask('Example.COM', 1)),
                $scope->spawn($ask('example.com', 28)),
            ];

            while (count($server->asked) < 2) {
                Task::sleep(0.001);
            }

            $gate->release();

            return [array_map(static fn(Task $task): mixed => $task->await(), $tasks), array_map(static fn(Query $query): array => [$query->name, $query->type], $server->asked)];
        });
    }));

    expect($seen)->toBe([[1, 1, 1, 1, 1], [['example.com', 1], ['example.com', 28]]]);
})->with(Backends::runners());

it('holds no more questions on the wire at once than its limit through a 50 ms window, twice the 25 ms a macOS runner wakes late, and answers every one once released', function (Closure $run, ?int $limit, int $asking): void {
    $gate = questionsGate(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes());
    $held = $limit ?? 32;
    $seen = $run(static fn(): array => NameServer::serve($gate->script(), static function (NameServer $server) use ($gate, $limit, $held, $asking): array {
        $client = Clients::to([$server->server]);
        $questions = $limit === null ? new Questions($client, new Reports()) : new Questions($client, new Reports(), $limit);

        return Scope::open(static function (Scope $scope) use ($questions, $server, $gate, $held, $asking): array {
            $tasks = array_map(static fn(int $number): Task => $scope->spawn(static fn(): int => count($questions->ask("q{$number}.example", 1, new Trace())->records)), range(1, $asking));

            while (count($server->asked) < $held) {
                Task::sleep(0.001);
            }

            Task::sleep(0.05);
            $during = count($server->asked);
            $gate->release();

            return [$during, array_sum(array_map(static fn(Task $task): mixed => $task->await(), $tasks)), count($server->asked)];
        });
    }));

    expect($seen)->toBe([$held, $asking, $asking]);
})->with(Backends::runners())->with([
    'a limit of 2 handed in, five questions' => [2, 5],
    'the default of 32, thirty-three questions' => [null, 33],
]);

it('follows an alias to the records the same reply carries for its target, comparing names without regard to case', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->record(5, Names::wire('web.example.com'), name: 'WWW.Example.com')->record(1, "\xc0\x00\x02\x01", name: 'Web.example.com')->bytes(),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('www.example.com', 1, new Trace());

            return [questionsRecords($outcome), $outcome->exists, count($server->asked)];
        },
    ));

    expect($seen)->toBe([[['Web.example.com', 1, "\xc0\x00\x02\x01"]], true, 1]);
})->with(Backends::runners());

it('asks for the target of an alias the reply leaves unfinished', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === 'www.example.com' ? questionsAlias($query, 'web.example.com') : $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('www.example.com', 1, new Trace());

            return [questionsRecords($outcome), $outcome->name, array_map(static fn(Query $query): string => $query->name, $server->asked)];
        },
    ));

    expect($seen)->toBe([[['web.example.com', 1, "\xc0\x00\x02\x01"]], 'www.example.com', ['www.example.com', 'web.example.com']]);
})->with(Backends::runners());

it('follows eight aliases across replies', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === 'n8.example' ? $query->reply()->a('192.0.2.1')->bytes() : questionsAlias($query, 'n' . ((int) substr($query->name, 1) + 1) . '.example'),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('n0.example', 1, new Trace());

            return [questionsRecords($outcome), $outcome->failure, count($server->asked)];
        },
    ));

    expect($seen)->toBe([[['n8.example', 1, "\xc0\x00\x02\x01"]], null, 9]);
})->with(Backends::runners());

it('fails on the ninth alias with the entry alias chain longer than 8, and asks no more', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => questionsAlias($query, 'n' . ((int) substr($query->name, 1) + 1) . '.example'),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('n0.example', 1, $trace = new Trace());
            $failure = $outcome->failure;

            return [$server->server, $failure instanceof LookupFailed ? [$failure->name, $failure->type, $failure->tries] : $failure, $trace->tries(), $outcome->records, $outcome->exists, count($server->asked)];
        },
    ));

    $tries = [['server' => $seen[0], 'outcome' => 'alias chain longer than 8']];

    expect($seen)->toBe([$seen[0], ['n0.example', 1, $tries], $tries, [], null, 9]);
})->with(Backends::runners());

it('fails with the entry alias loop when an alias leads back to a name already met, after two queries', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => questionsAlias($query, $query->name === 'a.example' ? 'b.example' : 'A.example'),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('a.example', 1, new Trace());
            $failure = $outcome->failure;

            return [$server->server, $failure instanceof LookupFailed ? $failure->tries : $failure, count($server->asked)];
        },
    ));

    expect($seen)->toBe([$seen[0], [['server' => $seen[0], 'outcome' => 'alias loop']], 2]);
})->with(Backends::runners());

it('returns the records of the name itself for type CNAME and for type ANY, following no alias, asking once each', function (Closure $run, int $type, array $records): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->record(5, Names::wire('web.example.com'))->record(1, "\xc0\x00\x02\x01", name: 'web.example.com')->bytes(),
        static function (NameServer $server) use ($type): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('www.example.com', $type, new Trace());

            return [questionsRecords($outcome), count($server->asked)];
        },
    ));

    expect($seen)->toBe([$records, 1]);
})->with(Backends::runners())->with([
    'CNAME' => [5, [['www.example.com', 5, Names::wire('web.example.com')]]],
    'ANY' => [255, [['www.example.com', 5, Names::wire('web.example.com')]]],
]);

it('gives every record it returns at most the lifetime of its answer, the least TTL on its chain and at most a day', function (Closure $run, string $name, int $type, array $ttls): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->record(5, Names::wire('target.example'), 5, name: 'alias.example')->record(1, "\xc0\x00\x02\x01", 1_000_000, name: 'target.example')->record(1, "\xc0\x00\x02\x02", 1_000_000, name: 'plain.example')->record(1, "\xc0\x00\x02\x03", 30, name: 'plain.example')->bytes(),
        static function (NameServer $server) use ($name, $type): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports(), cache: new Cache(Clients::config([$server->server]), new FakeClock('2027-01-01 00:00:00')));
            $ttls = static fn(Outcome $outcome): array => [$outcome->ttl, array_map(static fn(RecordInterface $record): int => $record->ttl, $outcome->records)];

            return [$ttls($questions->ask($name, $type, new Trace())), $ttls($questions->ask($name, $type, new Trace()))];
        },
    ));

    expect($seen)->toBe([$ttls, $ttls]);
})->with(Backends::runners())->with([
    'an address of 1,000,000 s behind an alias of 5 s' => ['alias.example', 1, [5, [5]]],
    'addresses of 1,000,000 s and 30 s' => ['plain.example', 1, [30, [30, 30]]],
    'every record of the name' => ['plain.example', 255, [30, [30, 30]]],
    'an address of 1,000,000 s alone' => ['target.example', 1, [86_400, [86_400]]],
]);

it('keeps of an answer to type ANY only the records the name asked owns, in any letter case, and serves the same from the cache', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->record(1, "\x06\x06\x06\x06", name: 'bank.example')->record(1, "\x01\x02\x03\x04")->record(16, "\x02hi", name: 'VICTIM.example')->bytes(),
        static function (NameServer $server): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports(), cache: new Cache(Clients::config([$server->server]), new FakeClock('2027-01-01 00:00:00')));

            return [questionsRecords($questions->ask('victim.example', 255, new Trace())), questionsRecords($questions->ask('victim.example', 255, new Trace())), count($server->asked)];
        },
    ));
    $owned = [['victim.example', 1, "\x01\x02\x03\x04"], ['VICTIM.example', 16, "\x02hi"]];

    expect($seen)->toBe([$owned, $owned, 1]);
})->with(Backends::runners());

it('takes a chain that ends in a reply that the name does not exist as the answer, with exists false and no records', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === 'www.example.com' ? questionsAlias($query, 'web.example.com') : $query->reply()->rcode(3)->soa('example.com', 60, 30)->bytes(),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('www.example.com', 1, new Trace());

            return [$outcome->records, $outcome->exists, $outcome->failure, count($server->asked)];
        },
    ));

    expect($seen)->toBe([[], false, null, 2]);
})->with(Backends::runners());

it('takes a chain the reply ends with a response code other than 0, or with an SOA for its target or the root, as the answer, and asks again under an SOA of another zone', function (Closure $run, Closure $end, bool $exists, int $asked): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === 'www.example.com' ? $end($query) : $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('www.example.com', 1, new Trace());

            return [count($outcome->records), $outcome->exists, count($server->asked)];
        },
    ));

    expect($seen)->toBe([$asked === 1 ? 0 : 1, $exists, $asked]);
})->with(Backends::runners())->with([
    'code 3' => [static fn(Query $query): string => $query->reply()->record(5, Names::wire('web.example.com'))->rcode(3)->bytes(), false, 1],
    'an SOA for the zone of the target' => [static fn(Query $query): string => $query->reply()->record(5, Names::wire('web.example.com'))->soa('Example.com', 60, 30)->bytes(), true, 1],
    'an SOA for the target itself' => [static fn(Query $query): string => $query->reply()->record(5, Names::wire('web.example.com'))->soa('web.example.com', 60, 30)->bytes(), true, 1],
    'an SOA for the root' => [static fn(Query $query): string => $query->reply()->record(5, Names::wire('web.example.com'))->soa('.', 60, 30)->bytes(), true, 1],
    'an SOA of another zone' => [static fn(Query $query): string => $query->reply()->record(5, Names::wire('web.example.com'))->soa('example.net', 60, 30)->bytes(), true, 2],
]);

it('answers a reply that the name does not exist with no records, exists false and no failure, from the server, in the seconds of its reply', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(3)->soa('example.com', 60, 30)->bytes(),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('missing.example.com', 1, new Trace());

            return [$outcome->name, $outcome->type, $outcome->source, $outcome->server === $server->server, $outcome->seconds > 0.0, $outcome->records, $outcome->exists, $outcome->failure, $outcome->ttl];
        },
    ));

    expect($seen)->toBe(['missing.example.com', 1, Source::Server, true, true, [], false, null, 30]);
})->with(Backends::runners());

it('answers a reply with no records and code 0 with exists true', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->bytes(),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('example.com', 16, new Trace());

            return [$outcome->records, $outcome->exists, $outcome->failure, count($server->asked)];
        },
    ));

    expect($seen)->toBe([[], true, null, 1]);
})->with(Backends::runners());

it('passes the failure of the client on as it is, with what the server did in the trace of the caller', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(2)->bytes(),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('example.com', 1, $trace = new Trace());
            $failure = $outcome->failure;

            return [$server->server, $failure instanceof LookupFailed ? $failure->tries : $failure, $trace->tries(), $outcome->server, $outcome->exists, $outcome->records];
        },
    ));

    $tries = [['server' => $seen[0], 'outcome' => 'server failure']];

    expect($seen)->toBe([$seen[0], $tries, $tries, $seen[0], null, []]);
})->with(Backends::runners());

it('fails with what the server did on a later step of an alias chain, under the name it asked on that step, as the answer to the name first asked', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->name === 'a.example' ? questionsAlias($query, 'b.example') : $query->reply()->rcode(2)->bytes(),
        static function (NameServer $server): array {
            $outcome = new Questions(Clients::to([$server->server]), new Reports())->ask('a.example', 1, $trace = new Trace());
            $failure = $outcome->failure;

            return [$server->server, $outcome->name, $failure instanceof LookupFailed ? [$failure->name, $failure->type, $failure->tries] : $failure, $trace->tries(), array_map(static fn(Query $query): string => $query->name, $server->asked)];
        },
    ));

    $tries = [['server' => $seen[0], 'outcome' => 'server failure']];

    expect($seen)->toBe([$seen[0], 'a.example', ['b.example', 1, $tries], $tries, ['a.example', 'b.example']]);
})->with(Backends::runners());

it('reports a question that four tasks share once', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $gate = questionsGate(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes());
    $seen = $run(static fn(): array => NameServer::serve($gate->script(), static function (NameServer $server) use ($gate, $events): array {
        $questions = new Questions(Clients::to([$server->server]), new Reports(events: $events));

        return Scope::open(static function (Scope $scope) use ($questions, $server, $gate): array {
            $tasks = array_map(static fn(): Task => $scope->spawn(static fn(): int => count($questions->ask('example.com', 1, new Trace())->records)), range(1, 4));

            while ($server->asked === []) {
                Task::sleep(0.001);
            }

            $gate->release();

            return [array_map(static fn(Task $task): mixed => $task->await(), $tasks), count($server->asked)];
        });
    }));

    expect($seen)->toBe([[1, 1, 1, 1], 1]);
    $events->assertDispatched(QuestionAnswered::class, static fn(QuestionAnswered $event): bool => $event->name === 'example.com' && count($event->records) === 1, times: 1);
    expect($events->dispatched())->toHaveCount(1);
})->with(Backends::runners());

it('sends a question again once the task that asked it alone was cancelled', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => $query->number === 1 ? null : $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports());

            return Scope::open(static function (Scope $scope) use ($questions, $server): array {
                $sender = $scope->spawn(static fn(): Outcome => $questions->ask('example.com', 1, new Trace()));

                while ($server->asked === []) {
                    Task::sleep(0.001);
                }

                $sender->cancel();

                return [count($questions->ask('example.com', 1, new Trace())->records), count($server->asked)];
            });
        },
    ));

    expect($seen)->toBe([1, 2]);
})->with(Backends::runners());

it('throws ResolverClosed in the task that sent a question and in the task that waits for it when another task closes the questions', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(): null => null,
        static function (NameServer $server): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports());

            return Scope::open(static function (Scope $scope) use ($questions, $server): array {
                $ask = static fn(): Closure => static function () use ($questions): string {
                    try {
                        $questions->ask('example.com', 1, new Trace());
                    } catch (ResolverClosed $closed) {
                        return $closed::class;
                    }

                    return 'answered';
                };
                $asking = [$scope->spawn($ask()), $scope->spawn($ask())];

                while ($server->asked === []) {
                    Task::sleep(0.001);
                }

                $questions->close();
                $questions->close();

                return [$asking[0]->await(), $asking[1]->await(), count($server->asked)];
            });
        },
    ));

    expect($seen)->toBe([ResolverClosed::class, ResolverClosed::class, 1]);
})->with(Backends::runners());

it('throws ResolverClosed from a question put to closed questions, and sends nothing', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports());
            $questions->close();

            try {
                $questions->ask('example.com', 1, new Trace());
            } catch (ResolverClosed $closed) {
                Task::sleep(0.001);

                return [$closed::class, $server->asked];
            }

            return [];
        },
    ));

    expect($seen)->toBe([ResolverClosed::class, []]);
})->with(Backends::runners());

it('answers the second identical question from the cache, asking no server, and reports it from the cache', function (Closure $run): void {
    $events = new FakeEventDispatcher();
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1', 120)->bytes(),
        static function (NameServer $server) use ($events): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports(events: $events), 32, new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00')));
            $first = $questions->ask('example.com', 1, new Trace());
            $second = $questions->ask('EXAMPLE.com', 1, new Trace());

            return [$first->source, $first->ttl, $second->source, $second->server, questionsRecords($second), count($server->asked)];
        },
    ));

    expect($seen)->toBe([Source::Server, 120, Source::Cache, null, [['example.com', 1, "\xc0\x00\x02\x01"]], 1]);
    expect(array_map(static fn(object $event): ?Source => $event instanceof QuestionAnswered ? $event->source : null, $events->dispatched()))->toBe([Source::Server, Source::Cache]);
})->with(Backends::runners());

it('reads no cached answer once closed, and throws ResolverClosed for a question it holds an answer to', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1', 120)->bytes(),
        static function (NameServer $server): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports(), 32, new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00')));
            $primed = $questions->ask('example.com', 1, new Trace())->source;
            $cached = $questions->ask('example.com', 1, new Trace())->source;
            $questions->close();

            try {
                $questions->ask('example.com', 1, new Trace());
            } catch (ResolverClosed $closed) {
                return [$primed, $cached, $closed::class, count($server->asked)];
            }

            return [$primed, $cached, null, count($server->asked)];
        },
    ));

    expect($seen)->toBe([Source::Server, Source::Cache, ResolverClosed::class, 1]);
})->with(Backends::runners());

it('asks the server again once the 60 s TTL has passed on the resolver clock, and not before', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1', 60)->bytes(),
        static function (NameServer $server): array {
            $clock = new FakeClock('2027-01-01 00:00:00');
            $questions = new Questions(Clients::to([$server->server]), new Reports(), 32, new Cache(Clients::config(), $clock));
            $asked = [];

            foreach ([0, 59, 1] as $seconds) {
                $clock->advance($seconds);
                $questions->ask('example.com', 1, new Trace());
                $asked[] = count($server->asked);
            }

            return $asked;
        },
    ));

    expect($seen)->toBe([1, 1, 2]);
})->with(Backends::runners());

it('asks the server for every question when the TTL is 0 or has its top bit set', function (Closure $run, int $ttl): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->record(1, "\xc0\x00\x02\x01", $ttl)->bytes(),
        static function (NameServer $server): array {
            $questions = new Questions(Clients::to([$server->server]), new Reports(), 32, new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00')));
            $outcomes = array_map(static fn(): Outcome => $questions->ask('example.com', 1, new Trace()), range(1, 3));

            return [array_map(static fn(Outcome $outcome): array => [$outcome->source, count($outcome->records), $outcome->ttl], $outcomes), count($server->asked)];
        },
    ));

    expect($seen)->toBe([array_fill(0, 3, [Source::Server, 1, 0]), 3]);
})->with(Backends::runners())->with(['a TTL of 0' => 0, 'a TTL with its top bit set' => 0x8000_0000]);

it('remembers that every server was silent for 1 s and that every server failed for 5 s on the resolver clock, with the 50 ms server timeout real and far below either', function (Closure $run, Closure $script, string $failure, int $held): void {
    $seen = $run(static fn(): array => NameServer::serve($script, static function (NameServer $server) use ($held): array {
        $clock = new FakeClock('2027-01-01 00:00:00');
        $questions = new Questions(Clients::to([$server->server], 0.05), new Reports(), 32, new Cache(Clients::config(), $clock));
        $first = $questions->ask('example.com', 1, new Trace());
        $clock->advance($held - 1);
        $kept = $questions->ask('example.com', 1, new Trace());
        $during = count($server->asked);
        $clock->advance(1);
        $again = $questions->ask('example.com', 1, new Trace());

        return [$first->failure::class, $first->ttl, $kept->source, $kept->failure === $first->failure, $during, $again->source, count($server->asked)];
    }));

    expect($seen)->toBe([$failure, $held, Source::Cache, true, 1, Source::Server, 2]);
})->with(Backends::runners())->with([
    'silent' => [static fn(): null => null, LookupTimedOut::class, 1],
    'failing' => [static fn(Query $query): string => $query->reply()->rcode(2)->bytes(), LookupFailed::class, 5],
]);

it('caches the real answer alone when forged replies come before it, and a timeout alone when only forged replies come', function (Closure $run, bool $real, array $records, ?string $failure): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): array => [
            $query->reply()->id($query->id ^ 1)->a('203.0.113.66')->bytes(),
            $query->reply()->question('evil.example')->a('203.0.113.66')->bytes(),
            $query->reply()->question($query->name, 28)->aaaa('2001:db8::66')->bytes(),
            "\x00\x01 not a message",
            ...($real ? [$query->reply()->a('192.0.2.1')->bytes()] : []),
        ],
        static function (NameServer $server): array {
            $cache = new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'));
            $questions = new Questions(Clients::to([$server->server], 0.05), new Reports(), 32, $cache);
            $questions->ask('example.com', 1, new Trace());
            $kept = $cache->get('example.com', 1);
            $again = $questions->ask('example.com', 1, new Trace());

            return [$kept?->source, $kept === null ? null : array_map(static fn(RecordInterface $record): string => $record->data, $kept->records), $kept?->failure === null ? null : $kept->failure::class, $again->source, count($server->asked)];
        },
    ));

    expect($seen)->toBe([Source::Cache, $records, $failure, Source::Cache, 1]);
})->with(Backends::runners())->with([
    'forged replies before the real one' => [true, ["\xc0\x00\x02\x01"], null],
    'forged replies alone' => [false, [], LookupTimedOut::class],
]);

it('keeps an answer reached through an alias for the alias TTL of 30 s, not the 300 s of its target', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->record(5, Names::wire('web.example.com'), 30)->record(1, "\xc0\x00\x02\x01", 300, 'web.example.com')->bytes(),
        static function (NameServer $server): array {
            $clock = new FakeClock('2027-01-01 00:00:00');
            $questions = new Questions(Clients::to([$server->server]), new Reports(), 32, new Cache(Clients::config(), $clock));
            $first = $questions->ask('www.example.com', 1, new Trace());
            $clock->advance(29);
            $kept = $questions->ask('www.example.com', 1, new Trace());
            $clock->advance(1);
            $questions->ask('www.example.com', 1, new Trace());

            return [$first->ttl, $kept->source, $kept->ttl, count($server->asked)];
        },
    ));

    expect($seen)->toBe([30, Source::Cache, 1, 2]);
})->with(Backends::runners());

it('answers the task that waits before the task that led writes the shared cache, and asks once, when the leader is cancelled inside a write that suspends', function (Closure $run): void {
    $gate = questionsGate(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes());
    $seen = $run(static fn(): array => NameServer::serve($gate->script(), static function (NameServer $server) use ($gate): array {
        $store = new Store();
        $entered = false;
        $store->setting = static function () use (&$entered): void {
            $entered = true;
            Task::sleep(10);
        };
        $questions = new Questions(Clients::to([$server->server]), new Reports(), 32, new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'), $store));

        return Scope::open(static function (Scope $scope) use ($questions, $server, $gate, &$entered): array {
            $leader = $scope->spawn(static fn(): Outcome => $questions->ask('example.com', 1, new Trace()));
            $waiter = $scope->spawn(static fn(): array => questionsRecords($questions->ask('example.com', 1, new Trace())));

            while ($server->asked === []) {
                Task::sleep(0.001);
            }

            $gate->release();

            while (!$entered) {
                Task::sleep(0.001);
            }

            $leader->cancel();

            return [$waiter->await(), count($server->asked)];
        });
    }));

    expect($seen)->toBe([[['example.com', 1, "\xc0\x00\x02\x01"]], 1]);
})->with(Backends::runners());

it('answers the task that waits and throws to the task that led what a shared cache throws that is not a CacheException', function (Closure $run): void {
    $gate = questionsGate(static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes());
    $seen = $run(static fn(): array => NameServer::serve($gate->script(), static function (NameServer $server) use ($gate): array {
        $store = new Store();
        $store->setting = static function (): void {
            throw new RuntimeException('The store is broken.');
        };
        $questions = new Questions(Clients::to([$server->server]), new Reports(), 32, new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'), $store));

        return Scope::open(static function (Scope $scope) use ($questions, $server, $gate): array {
            $leader = $scope->spawn(static function () use ($questions): string {
                try {
                    $questions->ask('example.com', 1, new Trace());
                } catch (RuntimeException $broken) {
                    return $broken->getMessage();
                }

                return 'answered';
            });
            $waiter = $scope->spawn(static fn(): array => questionsRecords($questions->ask('example.com', 1, new Trace())));

            while ($server->asked === []) {
                Task::sleep(0.001);
            }

            $gate->release();

            return [$waiter->await(), $leader->await(), count($server->asked)];
        });
    }));

    expect($seen)->toBe([[['example.com', 1, "\xc0\x00\x02\x01"]], 'The store is broken.', 1]);
})->with(Backends::runners());
