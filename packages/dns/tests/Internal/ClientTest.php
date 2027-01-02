<?php

declare(strict_types=1);

use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Paths;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\ScriptedOperations;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Internal\Client;
use PsrComponents\Dns\Internal\Config;
use PsrComponents\Dns\Internal\Reply;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Internal\Trace;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Tests\Support\Clients;
use PsrComponents\Dns\Tests\Support\NameServer;
use PsrComponents\Dns\Tests\Support\Query;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\Logged;

/** @return list<string> */
function clientAnswers(Reply $reply): array
{
    return array_map(static fn(RecordInterface $record): string => $record->data, $reply->message->answers ?? []);
}

/** @return list<string> */
function clientOutcomes(Trace $trace): array
{
    return array_column($trace->tries(), 'outcome');
}

function clientClosedPort(): int
{
    $socket = Udp::bind('127.0.0.1', 0);
    $port = (int) substr((string) strrchr($socket->local, ':'), 1);
    $socket->close();

    return $port;
}

function clientTruncates(Query $query): string
{
    return $query->transport === 'udp' ? $query->reply()->truncated()->bytes() : $query->reply()->a('192.0.2.1')->bytes();
}

it('drops forged replies and uses the real one that follows', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): array => [
            $query->reply()->id($query->id ^ 1)->a('203.0.113.66')->bytes(),
            $query->reply()->question('evil.example')->a('203.0.113.66')->bytes(),
            $query->reply()->question($query->name, 28)->aaaa('2001:db8::66')->bytes(),
            "\x00\x01 not a message",
            $query->reply()->a('192.0.2.1')->bytes(),
        ],
        static function (NameServer $server): array {
            $reply = Clients::to([$server->server])->ask('Example.com', 1, $trace = new Trace());

            return [$reply->failure, array_map(static fn(RecordInterface $record): string => $record->data, $reply->message->answers ?? []), $trace->tries(), count($server->asked)];
        },
    ));

    expect($seen)->toBe([null, ["\xc0\x00\x02\x01"], [], 1]);
})->with(Backends::runners());

it('drops its own query sent back to it and uses the reply that follows', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): array => [$query->bytes, $query->reply()->a('192.0.2.1')->bytes()],
        static function (NameServer $server): array {
            $reply = Clients::to([$server->server])->ask('example.com', 1, $trace = new Trace());

            return [clientAnswers($reply), $reply->server === $server->server, $reply->seconds > 0.0, $trace->tries()];
        },
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], true, true, []]);
})->with(Backends::runners());

it('counts a server that sent only forgeries as silent for the 50 ms of its one try', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): array => array_fill(0, 20, $query->reply()->id($query->id ^ 1)->a('203.0.113.66')->bytes()),
        static function (NameServer $server): array {
            $began = hrtime(true);
            $reply = Clients::to([$server->server], serverTimeout: 0.05)->ask('example.com', 1, $trace = new Trace());
            $waited = hrtime(true) - $began;
            $failure = $reply->failure;

            return [$failure instanceof LookupTimedOut ? $failure->seconds : $failure, $reply->message, clientOutcomes($trace), $waited >= 50_000_000, count($server->asked)];
        },
    ));

    expect($seen)->toBe([0.05, null, ['no reply'], true, 1]);
})->with(Backends::runners());

it('asks the next server when one answers that it failed', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(2)->bytes(),
        static fn(NameServer $failing): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
            static function (NameServer $working) use ($failing): array {
                $reply = Clients::to([$failing->server, $working->server])->ask('example.com', 1, $trace = new Trace());

                return [clientAnswers($reply), $reply->server === $working->server, $trace->tries() === [['server' => $failing->server, 'outcome' => 'server failure']], count($failing->asked), count($working->asked)];
            },
        ),
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], true, true, 1, 1]);
})->with(Backends::runners());

it('takes a reply that the name does not exist as the answer and asks no other server', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(3)->soa('example.com', 60, 30)->bytes(),
        static fn(NameServer $first): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
            static function (NameServer $second) use ($first): array {
                $reply = Clients::to([$first->server, $second->server])->ask('missing.example.com', 1, $trace = new Trace());

                return [$reply->failure, $reply->message?->rcode, count($reply->message->authority ?? []), $reply->server === $first->server, $trace->tries(), count($first->asked), count($second->asked)];
            },
        ),
    ));

    expect($seen)->toBe([null, 3, 1, true, [], 1, 0]);
})->with(Backends::runners());

it('counts a response code that is no answer as a failed try', function (int $code, string $outcome, Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode($code)->bytes(),
        static function (NameServer $server): array {
            $reply = Clients::to([$server->server])->ask('example.com', 16, $trace = new Trace());
            $failure = $reply->failure;

            return [$failure instanceof LookupFailed ? [$failure->name, $failure->type, $failure->tries === $trace->tries()] : $failure, $reply->message, $reply->server === $server->server, clientOutcomes($trace)];
        },
    ));

    expect($seen)->toBe([['example.com', 16, true], null, true, [$outcome]]);
})->with([
    'refused' => [5, 'refused'],
    'not implemented' => [4, 'response code 4'],
    'a server failure' => [2, 'server failure'],
])->with(Backends::runners());

it('goes through the servers as often as attempts says and times out after each of four tries stayed silent for its 50 ms', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(): null => null,
        static fn(NameServer $first): array => NameServer::serve(
            static fn(): null => null,
            static function (NameServer $second) use ($first): array {
                $logger = new FakeLogger();
                $began = hrtime(true);
                $reply = Clients::to([$first->server, $second->server], serverTimeout: 0.05, attempts: 2, reports: new Reports($logger))->ask('example.com', 28, $trace = new Trace());
                $waited = hrtime(true) - $began;
                $failure = $reply->failure;

                return [
                    $failure instanceof LookupTimedOut ? [$failure->name, $failure->type, $failure->seconds, $failure->tries === $trace->tries()] : $failure,
                    array_map(static fn(array $try): string => ($try['server'] === $first->server ? 'first' : 'second') . ': ' . $try['outcome'], $trace->tries()),
                    $waited >= 200_000_000,
                    count($first->asked),
                    count($second->asked),
                    array_map(static fn(Logged $logged): bool => $logged->level === LogLevel::Warning, $logger->logged()),
                ];
            },
        ),
    ));

    expect($seen)->toBe([['example.com', 28, 0.2, true], ['first: no reply', 'second: no reply', 'first: no reply', 'second: no reply'], true, 2, 2, [true, true]]);
})->with(Backends::runners());

it('fails rather than times out when one server stayed silent and another answered that it failed', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(): null => null,
        static fn(NameServer $silent): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->rcode(2)->bytes(),
            static function (NameServer $failing) use ($silent): array {
                $reply = Clients::to([$silent->server, $failing->server], serverTimeout: 0.05)->ask('example.com', 1, $trace = new Trace());

                return [$reply->failure instanceof LookupFailed, $reply->server === $failing->server, $reply->seconds >= 0.05, clientOutcomes($trace)];
            },
        ),
    ));

    expect($seen)->toBe([true, true, true, ['no reply', 'server failure']]);
})->with(Backends::runners());

it('starts one server further with each lookup when rotate is set, and at the first without it', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static fn(NameServer $first): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.2')->bytes(),
            static function (NameServer $second) use ($first): array {
                $seen = [];

                foreach ([true, false] as $rotate) {
                    $client = Clients::to([$first->server, $second->server], rotate: $rotate);

                    foreach ([1, 2, 3] as $lookup) {
                        $seen[] = $client->ask("lookup{$lookup}.example", 1, new Trace())->server === $first->server ? 'first' : 'second';
                    }
                }

                return $seen;
            },
        ),
    ));

    expect($seen)->toBe(['first', 'second', 'first', 'first', 'first', 'first']);
})->with(Backends::runners());

it('asks a server that stayed silent for its 50 ms after the others for 30 seconds of its own clock, and warns of it once', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => $query->number === 1 ? null : $query->reply()->a('192.0.2.1')->bytes(),
        static fn(NameServer $first): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.2')->bytes(),
            static function (NameServer $second) use ($first): array {
                $clock = new FakeClock('2027-01-01 00:00:00');
                $logger = new FakeLogger();
                $client = Clients::to([$first->server, $second->server], serverTimeout: 0.05, clock: $clock, reports: new Reports($logger));
                $seen = [];

                foreach ([0, 0, 29, 1] as $later) {
                    $clock->advance($later);
                    $trace = new Trace();
                    $seen[] = [clientAnswers($client->ask('example.com', 1, $trace)), clientOutcomes($trace), count($first->asked), count($second->asked)];
                }

                return [$seen, array_map(static fn(Logged $logged): array => [$logged->level, $logged->context === ['server' => $first->server, 'seconds' => 30], str_contains($logged->message, $first->server), $logged->template], $logger->logged())];
            },
        ),
    ));

    expect($seen)->toBe([
        [
            [["\xc0\x00\x02\x02"], ['no reply'], 1, 1],
            [["\xc0\x00\x02\x02"], [], 1, 2],
            [["\xc0\x00\x02\x02"], [], 1, 3],
            [["\xc0\x00\x02\x01"], [], 2, 3],
        ],
        [[LogLevel::Warning, true, true, 'The name server {server} did not answer and is asked after the others for {seconds} seconds.']],
    ]);
})->with(Backends::runners());

it('warns of a server once more when it is silent again 30 seconds of its own clock after it was set aside, in three tries of 50 ms each', function (Closure $run): void {
    $seen = $run(static function (): array {
        $clock = new FakeClock('2027-01-01 00:00:00');

        return NameServer::serve(
            static function (Query $query) use ($clock): null {
                if ($query->number === 3) {
                    $clock->advance(30);
                }

                return null;
            },
            static function (NameServer $server) use ($clock): array {
                $logger = new FakeLogger();
                Clients::to([$server->server], serverTimeout: 0.05, attempts: 3, clock: $clock, reports: new Reports($logger))->ask('example.com', 1, $trace = new Trace());

                return [clientOutcomes($trace), count($logger->logged())];
            },
        );
    });

    expect($seen)->toBe([['no reply', 'no reply', 'no reply'], 2]);
})->with(Backends::runners());

it('asks a server once more without EDNS0 when it answers the first query with a format error', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->edns ? $query->reply()->rcode(1)->bytes() : $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $reply = Clients::to([$server->server])->ask('example.com', 1, $trace = new Trace());

            return [clientAnswers($reply), $trace->tries(), array_map(static fn(Query $query): bool => $query->edns, $server->asked), array_map(static fn(Query $query): string => $query->name, $server->asked)];
        },
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], [], [true, false], ['example.com', 'example.com']]);
})->with(Backends::runners());

it('counts a format error to a query without EDNS0 as a failed try and asks the next server', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->rcode(1)->bytes(),
        static fn(NameServer $first): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
            static function (NameServer $second) use ($first): array {
                $reply = Clients::to([$first->server, $second->server])->ask('example.com', 1, $trace = new Trace());

                return [clientAnswers($reply), clientOutcomes($trace), array_map(static fn(Query $query): bool => $query->edns, $first->asked), array_map(static fn(Query $query): bool => $query->edns, $second->asked)];
            },
        ),
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], ['format error'], [true, false], [true]]);
})->with(Backends::runners());

it('counts a reply that promises a record it does not carry as malformed and asks the next server', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => substr_replace($query->reply()->bytes(), "\x00\x01", 6, 2),
        static fn(NameServer $first): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
            static function (NameServer $second) use ($first): array {
                $reply = Clients::to([$first->server, $second->server])->ask('example.com', 1, $trace = new Trace());

                return [clientAnswers($reply), clientOutcomes($trace), count($first->asked), count($second->asked)];
            },
        ),
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], ['malformed reply'], 1, 1]);
})->with(Backends::runners());

it('asks again over TCP when a reply over UDP is truncated, and keeps the connection for the next question', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        clientTruncates(...),
        static function (NameServer $server): array {
            $client = Clients::to([$server->server]);
            $trace = new Trace();
            $answers = [clientAnswers($client->ask('example.com', 1, $trace)), clientAnswers($client->ask('example.org', 1, $trace))];

            return [
                $answers,
                $trace->tries(),
                array_map(static fn(Query $query): string => $query->transport . ' ' . $query->name, $server->asked),
                $server->asked[0]->bytes === $server->asked[1]->bytes,
                $server->asked[2]->bytes === $server->asked[3]->bytes,
                array_map(static fn(Query $query): int => $query->connection, $server->asked),
                $server->connections,
            ];
        },
    ));

    expect($seen)->toBe([[["\xc0\x00\x02\x01"], ["\xc0\x00\x02\x01"]], [], ['udp example.com', 'tcp example.com', 'udp example.org', 'tcp example.org'], true, true, [0, 1, 0, 1], 1]);
})->with(Backends::runners());

it('uses a truncated reply over TCP as it is', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->truncated()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $reply = Clients::to([$server->server])->ask('example.com', 1, $trace = new Trace());

            return [clientAnswers($reply), (($reply->message->flags ?? 0) & 0x0200) !== 0, $trace->tries(), array_map(static fn(Query $query): string => $query->transport, $server->asked)];
        },
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], true, [], ['udp', 'tcp']]);
})->with(Backends::runners());

it('closes a TCP connection idle for 10 seconds of its own clock when it is next wanted, and keeps one idle for 9', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        clientTruncates(...),
        static function (NameServer $server): array {
            $clock = new FakeClock('2027-01-01 00:00:00');
            $client = Clients::to([$server->server], clock: $clock);
            $seen = [];

            foreach ([0, 9, 10] as $idle) {
                $clock->advance($idle);
                $client->ask('example.com', 1, new Trace());
                $seen[] = [$server->connections, $server->ended];
            }

            while ($server->ended === 0) {
                Task::sleep(0.001);
            }

            return [$seen[0], $seen[1], $seen[2][0], $server->ended];
        },
    ));

    expect($seen)->toBe([[1, 0], [1, 0], 2, 1]);
})->with(Backends::runners());

it('shares one TCP connection among twenty truncated lookups at once and hands each its own answer', function (Closure $run): void {
    $seen = $run(static function (): array {
        $held = [];

        return NameServer::serve(
            static function (Query $query) use (&$held): array|string|null {
                if ($query->transport === 'udp') {
                    return $query->reply()->truncated()->bytes();
                }

                $held[] = $query;

                return count($held) < 20 ? null : array_map(static fn(Query $each): string => $each->reply()->a('192.0.2.' . substr($each->name, 4, -8))->bytes(), array_reverse($held));
            },
            static function (NameServer $server): array {
                $client = Clients::to([$server->server]);
                $asks = [];

                for ($host = 1; $host <= 20; ++$host) {
                    $asks[$host] = static fn(): string => inet_ntop(clientAnswers($client->ask("host{$host}.example", 1, new Trace()))[0] ?? '') ?: 'none';
                }

                return [Scope::all($asks), $server->connections];
            },
        );
    });

    expect($seen)->toBe([array_combine(range(1, 20), array_map(static fn(int $host): string => "192.0.2.{$host}", range(1, 20))), 1]);
})->with(Backends::runners());

it('fails every question on a TCP connection that ends mid-message and asks them again on a new one', function (Closure $run): void {
    $seen = $run(static function (): array {
        $held = [];

        return NameServer::serve(
            static function (Query $query) use (&$held): Closure|string|null {
                if ($query->transport === 'udp') {
                    return $query->reply()->truncated()->bytes();
                }

                if ($query->connection > 1) {
                    return $query->reply()->a($query->name === 'a.example' ? '192.0.2.1' : '192.0.2.2')->bytes();
                }

                $held[] = $query;

                return count($held) < 2 ? null : static function (Connection $connection) use ($held): void {
                    $reply = $held[0]->reply()->a('203.0.113.66')->bytes();
                    $connection->write(pack('n', strlen($reply)) . substr($reply, 0, 10));
                    $connection->close();
                };
            },
            static function (NameServer $server): array {
                $client = Clients::to([$server->server], attempts: 2);
                $ask = static fn(string $name): Closure => static function () use ($client, $name): array {
                    $reply = $client->ask($name, 1, $trace = new Trace());

                    return [clientAnswers($reply), clientOutcomes($trace)];
                };

                return [Scope::all(['a' => $ask('a.example'), 'b' => $ask('b.example')]), $server->connections];
            },
        );
    });

    expect($seen)->toBe([['a' => [["\xc0\x00\x02\x01"], ['connection lost']], 'b' => [["\xc0\x00\x02\x02"], ['connection lost']]], 2]);
})->with(Backends::runners());

it('opens a new TCP connection inside the same try when the server has closed the one it kept', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): Closure|string => $query->transport === 'udp' ? $query->reply()->truncated()->bytes() : static function (Connection $connection) use ($query): void {
            $reply = $query->reply()->a('192.0.2.' . $query->connection)->bytes();
            $connection->write(pack('n', strlen($reply)) . $reply);
            $connection->close();
        },
        static function (NameServer $server): array {
            $client = Clients::to([$server->server]);
            $trace = new Trace();

            return [clientAnswers($client->ask('example.com', 1, $trace)), clientAnswers($client->ask('example.com', 1, $trace)), $trace->tries(), $server->connections];
        },
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], ["\xc0\x00\x02\x02"], [], 2]);
})->with(Backends::runners());

it('counts a server that is silent over TCP as silent once the 50 ms of the try are up, on a connection made before the try began', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => match (true) {
            $query->transport === 'udp' => $query->reply()->truncated()->bytes(),
            $query->name === 'warm.example' => $query->reply()->a('192.0.2.1')->bytes(),
            default => null,
        },
        static function (NameServer $server): array {
            $timeout = 5.0;
            $client = new Client(static function () use ($server, &$timeout): Config {
                return Config::of([$server->server], [], 1, $timeout, 1, false);
            }, new SystemClock(), new Reports());
            $warm = $client->ask('warm.example', 1, new Trace())->failure;
            $timeout = 0.05;
            $began = hrtime(true);
            $reply = $client->ask('example.com', 1, $trace = new Trace());
            $waited = hrtime(true) - $began;
            $failure = $reply->failure;

            return [$warm, $failure instanceof LookupTimedOut ? $failure->seconds : $failure, clientOutcomes($trace), $waited >= 50_000_000, array_map(static fn(Query $query): string => $query->transport, $server->asked), $server->connections];
        },
    ));

    expect($seen)->toBe([null, 0.05, ['no reply'], true, ['udp', 'tcp', 'udp', 'tcp'], 1]);
})->with(Backends::runners());

it('counts a reply over TCP that does not answer the question, or cannot be read, as malformed', function (Closure $reply, Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->transport === 'udp' ? $query->reply()->truncated()->bytes() : $reply($query),
        static function (NameServer $server): array {
            $reply = Clients::to([$server->server])->ask('example.com', 1, $trace = new Trace());

            return [$reply->failure instanceof LookupFailed, clientOutcomes($trace)];
        },
    ));

    expect($seen)->toBe([true, ['malformed reply']]);
})->with([
    'another name' => [static fn(Query $query): string => $query->reply()->question('other.example')->a('203.0.113.66')->bytes()],
    'another type' => [static fn(Query $query): string => $query->reply()->question($query->name, 28)->aaaa('2001:db8::66')->bytes()],
    'a query' => [static fn(Query $query): string => $query->bytes],
    'no message' => [static fn(Query $query): string => pack('n', $query->id) . ' not a message'],
    'a missing record' => [static fn(Query $query): string => substr_replace($query->reply()->bytes(), "\x00\x01", 6, 2)],
])->with(Backends::runners());

it('counts a server the system will not connect a socket to as one that cannot be reached', function (string $server, string $label, Closure $run): void {
    $seen = $run(static function () use ($server): array {
        $reply = Clients::to([$server])->ask('example.com', 1, $trace = new Trace());
        $operations = Loop::strand()?->loop->operations();

        return [$reply->failure instanceof LookupFailed, $reply->server, $trace->tries(), $operations instanceof ScriptedOperations ? count($operations->dialled) : null];
    });

    expect($seen)->toBe([true, $label, [['server' => $label, 'outcome' => 'cannot be reached']], 1]);
})->with([
    'IPv4' => ['192.0.2.9', '192.0.2.9:53'],
    'IPv6' => ['[2001:db8::9]:5353', '[2001:db8::9]:5353'],
])->with(Scripted::runners(['192.0.2.9' => Scripted::refuses('No route to host'), '2001:db8::9' => Scripted::refuses('No route to host')]));

it('counts a send the system refuses as a server that cannot be reached', function (Closure $run): void {
    $seen = $run(static function (): array {
        $operations = Loop::strand()?->loop->operations();

        if (!$operations instanceof ScriptedOperations) {
            return [];
        }

        $operations->sending = static function (string $datagram): void {
            if ((ord($datagram[2]) & 0x80) === 0 && substr($datagram, 10, 2) === "\x00\x00") {
                throw new PeerUnreachable('127.0.0.1', 53, 'Connection refused');
            }
        };

        return NameServer::serve(
            static fn(Query $query): string => $query->reply()->rcode(1)->bytes(),
            static fn(NameServer $first): array => NameServer::serve(
                static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
                static function (NameServer $second) use ($first): array {
                    $reply = Clients::to([$first->server, $second->server])->ask('example.com', 1, $trace = new Trace());

                    return [clientAnswers($reply), $trace->tries() === [['server' => $first->server, 'outcome' => 'cannot be reached']], array_map(static fn(Query $query): bool => $query->edns, $first->asked), count($second->asked)];
                },
            ),
        );
    });

    expect($seen)->toBe([["\xc0\x00\x02\x01"], true, [true], 1]);
})->with(Scripted::runners());

it('answers from the second server in under 1 s, not after the first\'s serverTimeout of 10 s, when nothing listens on the first, and asks the first again first at each lookup, with no warning', function (Closure $path, Closure $run): void {
    [$seen, $elapsed] = $path(static fn(): array => $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.2')->bytes(),
        static function (NameServer $second): array {
            $closed = clientClosedPort();
            $clock = new FakeClock('2027-01-01 00:00:00');
            $logger = new FakeLogger();
            $client = Clients::to(["127.0.0.1:{$closed}", $second->server], serverTimeout: 10.0, clock: $clock, reports: new Reports($logger));
            $began = hrtime(true);
            $seen = [];

            foreach ([0, 0, 29, 1] as $later) {
                $clock->advance($later);
                $trace = new Trace();
                $seen[] = [clientAnswers($client->ask('example.com', 1, $trace)), clientOutcomes($trace), count($second->asked)];
            }

            return [
                [$seen, $logger->logged()],
                (hrtime(true) - $began) / 1_000_000_000,
            ];
        },
    )));

    expect($seen)->toBe([
        [
            [["\xc0\x00\x02\x02"], ['cannot be reached'], 1],
            [["\xc0\x00\x02\x02"], ['cannot be reached'], 2],
            [["\xc0\x00\x02\x02"], ['cannot be reached'], 3],
            [["\xc0\x00\x02\x02"], ['cannot be reached'], 4],
        ],
        [],
    ])->and($elapsed)->toBeLessThan(1.0);
})->with(Paths::both())->with(Backends::runners());

it('fails as LookupFailed in under 1 s when its only server refuses, after two tries, not as LookupTimedOut after 2 × 10 s', function (Closure $path, Closure $run): void {
    [$failed, $tries, $label, $elapsed] = $path(static fn(): array => $run(static function (): array {
        $server = '127.0.0.1:' . clientClosedPort();
        $began = hrtime(true);
        $reply = Clients::to([$server], serverTimeout: 10.0, attempts: 2)->ask('example.com', 1, $trace = new Trace());

        return [$reply->failure instanceof LookupFailed, $trace->tries(), $server, (hrtime(true) - $began) / 1_000_000_000];
    }));

    expect([$failed, $tries])->toBe([true, [['server' => $label, 'outcome' => 'cannot be reached'], ['server' => $label, 'outcome' => 'cannot be reached']]])->and($elapsed)->toBeLessThan(1.0);
})->with(Paths::both())->with(Backends::runners());

it('warns once of a server that is silent for its 50 ms in one lookup and unreachable in the next', function (Closure $run): void {
    $seen = $run(static function (): array {
        $operations = Loop::strand()?->loop->operations();

        if (!$operations instanceof ScriptedOperations) {
            return [];
        }

        $sends = 0;
        $operations->sending = static function () use (&$sends): void {
            if (++$sends > 1) {
                throw new PeerUnreachable('127.0.0.1', 53, 'Connection refused');
            }
        };

        return NameServer::serve(
            static fn(Query $query): null => null,
            static function (NameServer $server): array {
                $logger = new FakeLogger();
                $client = Clients::to([$server->server], serverTimeout: 0.05, reports: new Reports($logger));
                $client->ask('example.com', 1, $first = new Trace());
                $client->ask('example.com', 1, $second = new Trace());

                return [clientOutcomes($first), clientOutcomes($second), count($logger->logged())];
            },
        );
    });

    expect($seen)->toBe([['no reply'], ['cannot be reached'], 1]);
})->with(Scripted::runners());

it('asks a server whose send the system refused once first again at the next lookup, gets its answer, and warns of nothing', function (Closure $run): void {
    $seen = $run(static function (): array {
        $operations = Loop::strand()?->loop->operations();

        if (!$operations instanceof ScriptedOperations) {
            return [];
        }

        $sent = 0;
        $operations->sending = static function (string $datagram) use (&$sent): void {
            if ((ord($datagram[2]) & 0x80) === 0 && $sent++ === 0) {
                throw new PeerUnreachable('127.0.0.1', 53, 'Connection refused');
            }
        };

        return NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
            static fn(NameServer $first): array => NameServer::serve(
                static fn(Query $query): string => $query->reply()->a('192.0.2.2')->bytes(),
                static function (NameServer $second) use ($first): array {
                    $logger = new FakeLogger();
                    $client = Clients::to([$first->server, $second->server], reports: new Reports($logger));
                    $seen = [];

                    foreach ([1, 2] as $lookup) {
                        $trace = new Trace();
                        $seen[] = [clientAnswers($client->ask("lookup{$lookup}.example", 1, $trace)), clientOutcomes($trace)];
                    }

                    return [...$seen, count($first->asked), count($logger->logged())];
                },
            ),
        );
    });

    expect($seen)->toBe([[["\xc0\x00\x02\x02"], ['cannot be reached']], [["\xc0\x00\x02\x01"], []], 1, 0]);
})->with(Scripted::runners());

it('counts a server whose address async will not take as one that cannot be reached, and uses the answer of the next server', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $reply = Clients::to(['192.0.2.9', $server->server])->ask('example.com', 1, $trace = new Trace());

            return [clientAnswers($reply), $reply->server === $server->server, $trace->tries(), count($server->asked)];
        },
    ));

    expect($seen)->toBe([["\xc0\x00\x02\x01"], true, [['server' => '192.0.2.9:53', 'outcome' => 'cannot be reached']], 1]);
})->with(Scripted::runners(['192.0.2.9' => static fn(): never => throw new InvalidOption('address', 'takes an IP address, optionally with a zone on IPv6 (fe80::1%en0), not this one')]));

it('counts a send that met the descriptor limit as a try with that outcome, and uses the answer of the next server', function (Closure $run): void {
    $seen = $run(static function (): array {
        $operations = Loop::strand()?->loop->operations();

        if (!$operations instanceof ScriptedOperations) {
            return [];
        }

        $met = false;
        $operations->sending = static function (string $datagram) use (&$met): void {
            if (!$met && (ord($datagram[2]) & 0x80) === 0) {
                $met = true;

                throw new DescriptorLimit(1_024);
            }
        };

        return NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
            static fn(NameServer $first): array => NameServer::serve(
                static fn(Query $query): string => $query->reply()->a('192.0.2.2')->bytes(),
                static function (NameServer $second) use ($first): array {
                    $reply = Clients::to([$first->server, $second->server])->ask('example.com', 1, $trace = new Trace());

                    return [clientAnswers($reply), $reply->server === $second->server, $trace->tries() === [['server' => $first->server, 'outcome' => 'descriptor limit']], count($first->asked), count($second->asked)];
                },
            ),
        );
    });

    expect($seen)->toBe([["\xc0\x00\x02\x02"], true, true, 0, 1]);
})->with(Scripted::runners());

it('counts a socket numbered past the 1,023 that stream_select can watch as a try that met the descriptor limit, at each server in turn', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $files = new ArrayObject();

    try {
        $seen = new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static fn(): array => NameServer::serve(
            static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
            static fn(NameServer $first): array => NameServer::serve(
                static fn(Query $query): string => $query->reply()->a('192.0.2.2')->bytes(),
                static function (NameServer $second) use ($first, $files): array {
                    for ($i = 0; $i < 1_030; ++$i) {
                        $files[] = fopen(__FILE__, 'r');
                    }

                    $reply = Clients::to([$first->server, $second->server])->ask('example.com', 1, $trace = new Trace());

                    while (count($first->asked) + count($second->asked) < 2) {
                        Task::sleep(0.001);
                    }

                    return [
                        $reply->failure instanceof LookupFailed,
                        $trace->tries() === [['server' => $first->server, 'outcome' => 'descriptor limit'], ['server' => $second->server, 'outcome' => 'descriptor limit']],
                        count($first->asked),
                        count($second->asked),
                    ];
                },
            ),
        ));
    } finally {
        array_map(fclose(...), array_filter($files->getArrayCopy(), is_resource(...)));
        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }

    expect($seen)->toBe([true, true, 1, 1]);
})->skip(!function_exists('posix_setrlimit'), 'cannot raise the descriptor limit to 1,200');

it('adds a try that a deadline of 50 ms around the call cut off, a hundredth of the 5 s the server had, and lets the deadline pass', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(): null => null,
        static function (NameServer $server): array {
            $client = Clients::to([$server->server], serverTimeout: 5.0);
            $trace = new Trace();

            try {
                Scope::open(static fn(): Reply => $client->ask('example.com', 1, $trace), timeout: 0.05);
            } catch (TimedOut $timedOut) {
                return [$timedOut->operation, $timedOut->seconds, $trace->tries() === [['server' => $server->server, 'outcome' => 'cut off']]];
            }

            return [];
        },
    ));

    expect($seen)->toBe(['scope', 0.05, true]);
})->with(Backends::runners());

it('throws ResolverClosed in a task that waits for a silent server when another task closes the client', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(): null => null,
        static fn(NameServer $server): array => Scope::open(static function (Scope $scope) use ($server): array {
            $client = Clients::to([$server->server]);
            $trace = new Trace();
            $asking = $scope->spawn(static function () use ($client, $trace): string {
                try {
                    $client->ask('example.com', 1, $trace);
                } catch (ResolverClosed $closed) {
                    return $closed::class;
                }

                return 'answered';
            });

            while ($server->asked === []) {
                Task::sleep(0.001);
            }

            $client->close();
            $client->close();

            return [$asking->await(), $trace->tries()];
        }),
    ));

    expect($seen)->toBe([ResolverClosed::class, []]);
})->with(Backends::runners());

it('throws ResolverClosed in every task that waits for a reply over TCP when another task closes the client', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): ?string => $query->transport === 'udp' ? $query->reply()->truncated()->bytes() : null,
        static fn(NameServer $server): array => Scope::open(static function (Scope $scope) use ($server): array {
            $client = Clients::to([$server->server]);
            $ask = static fn(string $name): Closure => static function () use ($client, $name): string {
                try {
                    $client->ask($name, 1, new Trace());
                } catch (ResolverClosed $closed) {
                    return $closed::class;
                }

                return 'answered';
            };
            $asking = [$scope->spawn($ask('a.example')), $scope->spawn($ask('b.example'))];

            while (count(array_filter($server->asked, static fn(Query $query): bool => $query->transport === 'tcp')) < 2) {
                Task::sleep(0.001);
            }

            $client->close();
            $client->close();

            return [$asking[0]->await(), $asking[1]->await(), $server->connections];
        }),
    ));

    expect($seen)->toBe([ResolverClosed::class, ResolverClosed::class, 1]);
})->with(Backends::runners());

it('throws ResolverClosed from a question put to a closed client, and sends nothing', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): string => $query->reply()->a('192.0.2.1')->bytes(),
        static function (NameServer $server): array {
            $client = Clients::to([$server->server]);
            $client->close();
            $trace = new Trace();

            try {
                $client->ask('example.com', 1, $trace);
            } catch (ResolverClosed $closed) {
                Task::sleep(0.001);

                return [$closed::class, $trace->tries(), $server->asked];
            }

            return [];
        },
    ));

    expect($seen)->toBe([ResolverClosed::class, [], []]);
})->with(Backends::runners());
