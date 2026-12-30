<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\ScriptedOperations;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Internal\Decoder;
use PsrComponents\Dns\Internal\Encoder;
use PsrComponents\Dns\Internal\Inherited;
use PsrComponents\Dns\Internal\Lost;
use PsrComponents\Dns\Internal\Process;
use PsrComponents\Dns\Internal\Streams;
use PsrComponents\Dns\Tests\Support\NameServer;
use PsrComponents\Dns\Tests\Support\Query;

/** @return array{int, ?string, string}|null */
function streamsRead(?string $reply): ?array
{
    if ($reply === null) {
        return null;
    }

    $message = Decoder::message($reply);

    return [$message->id, $message->name, implode(' ', array_map(static fn(object $record): string => (string) inet_ntop($record->data), $message->answers))];
}

function streamsAsk(Streams $streams, NameServer|int $server, int $id, string $name, float $seconds = 5.0, string $address = '127.0.0.1'): Closure
{
    return static fn(): ?array => streamsRead($streams->exchange($address, is_int($server) ? $server : $server->port, $id, Encoder::query($id, $name, 1), hrtime(true) + (int) ($seconds * 1_000_000_000)));
}

function streamsCaught(Closure $ask): Closure
{
    return static function () use ($ask): mixed {
        try {
            return $ask();
        } catch (ResolverClosed|Lost|ConnectFailed|DescriptorLimit|InvalidOption $thrown) {
            return $thrown::class;
        }
    };
}

function streamsAnswers(Query $query): string
{
    return $query->reply()->a('192.0.2.' . $query->id)->bytes();
}

it('keeps one connection a server and answers each query with its own reply', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        streamsAnswers(...),
        static function (NameServer $server): array {
            $streams = new Streams(new SystemClock());
            $seen = [streamsAsk($streams, $server, 1, 'a.example')(), streamsAsk($streams, $server, 2, 'b.example')(), $streams->partial(), $server->connections, $server->ended];
            $streams->close();
            $streams->close();

            while ($server->ended === 0) {
                Task::sleep(0.001);
            }

            return [...$seen, $server->ended, array_map(static fn(Query $query): string => "{$query->transport} {$query->connection} {$query->number} {$query->name}", $server->asked)];
        },
    ));

    expect($seen)->toBe([[1, 'a.example', '192.0.2.1'], [2, 'b.example', '192.0.2.2'], 0, 1, 0, 1, ['tcp 1 1 a.example', 'tcp 1 2 b.example']]);
})->with(Backends::runners());

it('hands the reading on when the reading task is cancelled', function (Closure $run): void {
    $seen = $run(static function (): array {
        $release = new Condition();
        $held = [];

        return NameServer::serve(
            static function (Query $query) use ($release, &$held): ?Closure {
                $held[] = $query;

                return count($held) < 2 ? null : static function (Connection $connection) use ($release, $held): void {
                    $replies = array_map(static fn(Query $each): string => pack('n', strlen(streamsAnswers($each))) . streamsAnswers($each), $held);
                    $connection->write(substr($replies[0], 0, 12));
                    $release->wait();
                    $connection->write(substr($replies[0], 12) . $replies[1]);
                };
            },
            static fn(NameServer $server): array => Scope::open(static function (Scope $scope) use ($server, $release): array {
                $streams = new Streams(new SystemClock());
                $first = $scope->spawn(streamsAsk($streams, $server, 1, 'a.example'));
                $second = $scope->spawn(streamsAsk($streams, $server, 2, 'b.example'));

                while ($streams->partial() === 0) {
                    Task::sleep(0.001);
                }

                $held = $streams->partial();
                $first->cancel();
                $release->wake();

                return [$held, $second->await(), $first->done, $streams->partial(), $server->connections, array_map(static fn(Query $query): int => $query->id, $server->asked)];
            }),
        );
    });

    expect($seen)->toBe([12, [2, 'b.example', '192.0.2.2'], true, 0, 1, [1, 2]]);
})->with(Backends::runners());

it('sends a query whose ID already waits on the connection under a free one and hands its reply back under the ID of its caller', function (Closure $run): void {
    $seen = $run(static function (): array {
        $held = [];

        return NameServer::serve(
            static function (Query $query) use (&$held): ?array {
                $held[] = $query;

                return count($held) < 2 ? null : array_map(static fn(Query $each): string => $each->reply()->a($each->name === 'a.example' ? '192.0.2.1' : '192.0.2.2')->bytes(), array_reverse($held));
            },
            static function (NameServer $server): array {
                $streams = new Streams(new SystemClock());
                $replies = Scope::all(['a' => streamsAsk($streams, $server, 7, 'a.example'), 'b' => streamsAsk($streams, $server, 7, 'b.example')]);
                $sent = array_map(static fn(Query $query): int => $query->id, $server->asked);

                return [$replies, $sent[0], $sent[1] !== 7, $server->connections];
            },
        );
    });

    expect($seen)->toBe([['a' => [7, 'a.example', '192.0.2.1'], 'b' => [7, 'b.example', '192.0.2.2']], 7, true, 1]);
})->with(Backends::runners());

it('drops a reply nobody waits for, a message too short to carry an ID and a second reply to a query already answered', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): Closure => static function (Connection $connection) use ($query): void {
            $connection->write(implode('', array_map(static fn(string $message): string => pack('n', strlen($message)) . $message, [
                "\x09",
                $query->reply()->id($query->id ^ 1)->a('203.0.113.66')->bytes(),
                streamsAnswers($query),
                $query->reply()->a('203.0.113.66')->bytes(),
                '',
            ])));
        },
        static function (NameServer $server): array {
            $streams = new Streams(new SystemClock());

            return [streamsAsk($streams, $server, 1, 'a.example')(), streamsAsk($streams, $server, 2, 'b.example')(), $streams->partial(), $server->connections];
        },
    ));

    expect($seen)->toBe([[1, 'a.example', '192.0.2.1'], [2, 'b.example', '192.0.2.2'], 0, 1]);
})->with(Backends::runners());

it('answers null when 50 ms pass with no reply on a connection made before, and drops the reply when it comes after all', function (Closure $run): void {
    $seen = $run(static function (): array {
        $held = [];

        return NameServer::serve(
            static function (Query $query) use (&$held): string|array|null {
                if ($query->name === 'w.example') {
                    return streamsAnswers($query);
                }

                $held[] = $query;

                return count($held) < 2 ? null : array_map(streamsAnswers(...), $held);
            },
            static function (NameServer $server): array {
                $streams = new Streams(new SystemClock());
                $warm = streamsAsk($streams, $server, 3, 'w.example')();
                $began = hrtime(true);
                $late = streamsAsk($streams, $server, 1, 'a.example', 0.05)();
                $waited = hrtime(true) - $began;

                return [$warm, $late, $waited >= 50_000_000, streamsAsk($streams, $server, 2, 'b.example')(), $server->connections];
            },
        );
    });

    expect($seen)->toBe([[3, 'w.example', '192.0.2.3'], null, true, [2, 'b.example', '192.0.2.2'], 1]);
})->with(Backends::runners());

it('answers null to a task whose 50 ms are up while another task, with 5 s, reads', function (Closure $run): void {
    $seen = $run(static function (): array {
        $release = new Condition();
        $held = [];

        return NameServer::serve(
            static function (Query $query) use ($release, &$held): ?Closure {
                $held[] = $query;

                return count($held) < 2 ? null : static function (Connection $connection) use ($release, $held): void {
                    $release->wait();
                    $connection->write(implode('', array_map(static fn(Query $each): string => pack('n', strlen(streamsAnswers($each))) . streamsAnswers($each), array_reverse($held))));
                };
            },
            static fn(NameServer $server): array => Scope::open(static function (Scope $scope) use ($server, $release): array {
                $streams = new Streams(new SystemClock());
                $reading = $scope->spawn(streamsAsk($streams, $server, 1, 'a.example'));
                $waiting = $scope->spawn(streamsAsk($streams, $server, 2, 'b.example', 0.05));
                $late = $waiting->await();
                $release->wake();

                return [$late, $reading->await(), $server->connections];
            }),
        );
    });

    expect($seen)->toBe([null, [1, 'a.example', '192.0.2.1'], 1]);
})->with(Backends::runners());

it('answers null on the connection it keeps when the time is up before it starts, and opens no other', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        streamsAnswers(...),
        static function (NameServer $server): array {
            $streams = new Streams(new SystemClock());

            return [streamsAsk($streams, $server, 1, 'a.example')(), streamsAsk($streams, $server, 2, 'b.example', 0.0)(), $server->connections];
        },
    ));

    expect($seen)->toBe([[1, 'a.example', '192.0.2.1'], null, 1]);
})->with(Backends::runners());

it('hands a reply to its waiter though the connection ended right behind it, and asks the question left open on a new connection', function (Closure $run): void {
    $seen = $run(static function (): array {
        $held = [];

        return NameServer::serve(
            static function (Query $query) use (&$held): Closure|string|null {
                if ($query->connection > 1) {
                    return streamsAnswers($query);
                }

                $held[] = $query;

                return count($held) < 2 ? null : static function (Connection $connection) use ($query): void {
                    $connection->write(pack('n', strlen(streamsAnswers($query))) . streamsAnswers($query));
                    $connection->close();
                };
            },
            static fn(NameServer $server): array => Scope::open(static function (Scope $scope) use ($server): array {
                $streams = new Streams(new SystemClock());
                $reading = $scope->spawn(streamsAsk($streams, $server, 1, 'a.example'));
                $waiting = $scope->spawn(streamsAsk($streams, $server, 2, 'b.example'));

                return [$waiting->await(), $reading->await(), $server->connections, array_map(static fn(Query $query): string => "{$query->connection} {$query->name}", $server->asked)];
            }),
        );
    });

    expect($seen)->toBe([[2, 'b.example', '192.0.2.2'], [1, 'a.example', '192.0.2.1'], 2, ['1 a.example', '1 b.example', '2 a.example']]);
})->with(Backends::runners());

it('fails with Lost when a connection that has answered nothing ends, and opens no other', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(): Closure => static function (Connection $connection): void {
            $connection->close();
        },
        static function (NameServer $server): array {
            $streams = new Streams(new SystemClock());

            return [streamsCaught(streamsAsk($streams, $server, 1, 'a.example'))(), $server->connections, $streams->partial()];
        },
    ));

    expect($seen)->toBe([Lost::class, 1, 0]);
})->with(Backends::runners());

it('fails with Lost when the server resets the connection, which async reports as ConnectionLost', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($listener, false);
        $streams = new Streams(new SystemClock());
        $query = Encoder::query(1, 'a.example', 1);
        $frame = pack('n', strlen($query)) . $query;
        $asking = $scope->spawn(streamsCaught(streamsAsk($streams, (int) substr($name, (int) strrpos($name, ':') + 1), 1, 'a.example')));
        $server = false;

        while ($server === false) {
            Task::sleep(0.001);
            $server = @stream_socket_accept($listener, 0);
        }

        stream_set_blocking($server, false);

        while (stream_socket_recvfrom($server, strlen($frame), STREAM_PEEK) !== $frame) {
            Task::sleep(0.001);
        }

        fclose($server);
        fclose($listener);

        return [$asking->await(), $streams->partial()];
    }, timeout: 10));

    expect($seen)->toBe([Lost::class, 0]);
})->with(Backends::runners());

it('replaces a kept connection that ended only once inside one exchange', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        static fn(Query $query): Closure => static function (Connection $connection) use ($query): void {
            if ($query->connection === 1) {
                $connection->write(pack('n', strlen(streamsAnswers($query))) . streamsAnswers($query));
            }

            $connection->close();
        },
        static function (NameServer $server): array {
            $streams = new Streams(new SystemClock());

            return [streamsAsk($streams, $server, 1, 'a.example')(), streamsCaught(streamsAsk($streams, $server, 2, 'b.example'))(), $server->connections];
        },
    ));

    expect($seen)->toBe([[1, 'a.example', '192.0.2.1'], Lost::class, 2]);
})->with(Backends::runners());

it('lets ConnectFailed through when the server cannot be connected to', function (Closure $run): void {
    $seen = $run(static function (): array {
        $streams = new Streams(new SystemClock());

        return [streamsCaught(streamsAsk($streams, 53, 1, 'a.example', address: '192.0.2.9'))(), streamsCaught(streamsAsk($streams, 53, 2, 'b.example', address: '192.0.2.9'))()];
    });

    expect($seen)->toBe([ConnectFailed::class, ConnectFailed::class]);
})->with(Scripted::runners(['192.0.2.9' => Scripted::refuses('Connection refused')]));

it('lets DescriptorLimit through when the connect meets it, and connects anew for the next question', function (Closure $run): void {
    $seen = $run(static function (): array {
        $streams = new Streams(new SystemClock());
        $operations = Loop::strand()?->loop->operations();

        return [
            streamsCaught(streamsAsk($streams, 53, 1, 'a.example', address: '192.0.2.9'))(),
            streamsCaught(streamsAsk($streams, 53, 2, 'b.example', address: '192.0.2.9'))(),
            $operations instanceof ScriptedOperations ? count($operations->dialled) : null,
        ];
    });

    expect($seen)->toBe([DescriptorLimit::class, DescriptorLimit::class, 2]);
})->with(Scripted::runners(['192.0.2.9' => static fn(): never => throw new DescriptorLimit(1_024)]));

it('lets the InvalidOption of async through when the connect will not take the address, and connects anew for the next question', function (Closure $run): void {
    $seen = $run(static function (): array {
        $streams = new Streams(new SystemClock());
        $operations = Loop::strand()?->loop->operations();

        return [
            streamsCaught(streamsAsk($streams, 53, 1, 'a.example', address: '192.0.2.9'))(),
            streamsCaught(streamsAsk($streams, 53, 2, 'b.example', address: '192.0.2.9'))(),
            $operations instanceof ScriptedOperations ? count($operations->dialled) : null,
        ];
    });

    expect($seen)->toBe([InvalidOption::class, InvalidOption::class, 2]);
})->with(Scripted::runners(['192.0.2.9' => static fn(): never => throw new InvalidOption('address', 'takes an IP address, optionally with a zone on IPv6 (fe80::1%en0), not this one')]));

it('answers null when the server has not accepted the connection after 50 ms, and when the time is up before it connects', function (Closure $run): void {
    $seen = $run(static function (): array {
        $streams = new Streams(new SystemClock());
        $began = hrtime(true);
        $late = streamsAsk($streams, 53, 1, 'a.example', 0.05, '192.0.2.9')();

        return [$late, hrtime(true) - $began >= 50_000_000, streamsAsk($streams, 53, 2, 'b.example', 0.0, '192.0.2.9')()];
    });

    expect($seen)->toBe([null, true, null]);
})->with(Scripted::runners(['192.0.2.9' => Scripted::dead()]));

it('makes one connection for tasks that want one at once, and answers null to a task whose time is up while another connects', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        streamsAnswers(...),
        static fn(NameServer $server): array => Scope::open(static function (Scope $scope) use ($server): array {
            $streams = new Streams(new SystemClock());
            $asking = [
                $scope->spawn(streamsAsk($streams, $server, 1, 'a.example', address: '192.0.2.9')),
                $scope->spawn(streamsAsk($streams, $server, 2, 'b.example', address: '192.0.2.9')),
                $scope->spawn(streamsAsk($streams, $server, 3, 'c.example', 0.0, '192.0.2.9')),
            ];
            $operations = Loop::strand()?->loop->operations();

            return [array_map(static fn(Task $task): mixed => $task->await(), $asking), $server->connections, $operations instanceof ScriptedOperations ? $operations->dialled : null];
        }),
    ));

    expect($seen)->toBe([[[1, 'a.example', '192.0.2.1'], [2, 'b.example', '192.0.2.2'], null], 1, ['192.0.2.9']]);
})->with(Scripted::runners(['192.0.2.9' => Scripted::after(0.05, '127.0.0.1')]));

it('lets a waiting task make the connection when the task that was making it is cancelled', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        streamsAnswers(...),
        static fn(NameServer $server): array => Scope::open(static function (Scope $scope) use ($server): array {
            $streams = new Streams(new SystemClock());
            $operations = Loop::strand()?->loop->operations();

            if (!$operations instanceof ScriptedOperations) {
                return [];
            }

            $connecting = $scope->spawn(streamsAsk($streams, $server, 1, 'a.example', address: '192.0.2.9'));
            $waiting = $scope->spawn(streamsAsk($streams, $server, 2, 'b.example', address: '192.0.2.9'));

            while ($operations->dialled === []) {
                Task::pass();
            }

            Task::pass();
            $connecting->cancel();

            return [$waiting->await(), $connecting->done, $server->connections, count($operations->dialled)];
        }),
    ));

    expect($seen)->toBe([[2, 'b.example', '192.0.2.2'], true, 1, 2]);
})->with(Scripted::runners(['192.0.2.9' => Scripted::after(0.05, '127.0.0.1')]));

it('throws ResolverClosed once it is closed: in a task that connects, in one that waits for that connection, and in any later call', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        streamsAnswers(...),
        static fn(NameServer $server): array => Scope::open(static function (Scope $scope) use ($server): array {
            $streams = new Streams(new SystemClock());
            $operations = Loop::strand()?->loop->operations();

            if (!$operations instanceof ScriptedOperations) {
                return [];
            }

            $connecting = $scope->spawn(streamsCaught(streamsAsk($streams, $server, 1, 'a.example', address: '192.0.2.9')));
            $waiting = $scope->spawn(streamsCaught(streamsAsk($streams, $server, 2, 'b.example', address: '192.0.2.9')));

            while ($operations->dialled === []) {
                Task::pass();
            }

            Task::pass();
            $streams->close();
            $seen = [$waiting->await(), $connecting->await(), streamsCaught(streamsAsk($streams, $server, 3, 'c.example'))()];

            while ($server->ended === 0) {
                Task::sleep(0.001);
            }

            return [...$seen, $server->connections, $server->ended, $server->asked];
        }),
    ));

    expect($seen)->toBe([ResolverClosed::class, ResolverClosed::class, ResolverClosed::class, 1, 1, []]);
})->with(Scripted::runners(['192.0.2.9' => Scripted::after(0.05, '127.0.0.1')]));

it('sets aside the connections it holds when the process ID changes, opens its own, and leaves those it set aside open when it is closed', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        streamsAnswers(...),
        static function (NameServer $server): array {
            Process::$source = static fn(): int => 1;
            $streams = new Streams(new SystemClock());
            $first = streamsAsk($streams, $server, 1, 'a.example')();
            Process::$source = static fn(): int => 2;
            $seen = [$first, streamsAsk($streams, $server, 2, 'b.example')(), $server->connections, $server->ended, count(Inherited::$held)];
            $held = Inherited::$held[0] ?? null;
            $streams->close();

            while ($server->ended === 0) {
                Task::sleep(0.001);
            }

            if (!$held instanceof Connection) {
                return [...$seen, null];
            }

            $query = Encoder::query(3, 'c.example', 1);
            $held->write(pack('n', strlen($query)) . $query);
            $reply = '';

            while ((strlen($reply) < 2 || strlen($reply) < 2 + unpack('n', $reply)[1]) && ($bytes = $held->read(timeout: 5)) !== null && $bytes !== '') {
                $reply .= $bytes;
            }

            return [...$seen, streamsRead(substr($reply, 2)), $server->connections, $server->ended];
        },
    ));

    expect($seen)->toBe([[1, 'a.example', '192.0.2.1'], [2, 'b.example', '192.0.2.2'], 2, 0, 1, [3, 'c.example', '192.0.2.3'], 2, 1]);
})->with(Backends::runners());

/**
 * @template T
 * @param Closure(): T $body
 * @return array{T, list<string>}
 */
function streamsQuiet(Closure $body): array
{
    $raised = [];
    set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$raised): bool {
        $raised[] = basename($file) . ":{$line}: {$message}";

        return true;
    });

    try {
        return [$body(), $raised];
    } finally {
        restore_error_handler();
    }
}

it('lets a task waiting for its reply when the process ID changes take it on the connection it inherited, and keeps the connection opened after', function (Closure $run): void {
    $seen = $run(static function (): array {
        $release = new Condition();

        return NameServer::serve(
            static fn(Query $query): Closure|string => $query->name !== 'a.example' ? streamsAnswers($query) : static function (Connection $connection) use ($query, $release): void {
                $release->wait();
                $connection->write(pack('n', strlen(streamsAnswers($query))) . streamsAnswers($query));
            },
            static fn(NameServer $server): array => streamsQuiet(static fn(): array => Scope::open(static function (Scope $scope) use ($server, $release): array {
                Process::$source = static fn(): int => 1;
                $streams = new Streams(new SystemClock());
                $waiting = $scope->spawn(streamsAsk($streams, $server, 1, 'a.example'));

                while ($server->asked === []) {
                    Task::sleep(0.001);
                }

                Process::$source = static fn(): int => 2;
                $second = streamsAsk($streams, $server, 2, 'b.example')();
                $release->wake();
                $first = $waiting->await();
                $third = streamsAsk($streams, $server, 3, 'c.example')();

                return [$first, $second, $third, count(Inherited::$held), $streams->partial(), $server->connections, array_map(static fn(Query $query): string => "{$query->connection} {$query->name}", $server->asked)];
            })),
        );
    });

    expect($seen)->toBe([[[1, 'a.example', '192.0.2.1'], [2, 'b.example', '192.0.2.2'], [3, 'c.example', '192.0.2.3'], 1, 0, 2, ['1 a.example', '2 b.example', '2 c.example']], []]);
})->with(Backends::runners());

it('leaves the connection opened after the process ID changed kept when the connection a task inherited ends under it', function (Closure $run): void {
    $seen = $run(static function (): array {
        $release = new Condition();

        return NameServer::serve(
            static fn(Query $query): Closure|string => $query->name !== 'a.example' ? streamsAnswers($query) : static function (Connection $connection) use ($release): void {
                $release->wait();
                $connection->close();
            },
            static fn(NameServer $server): array => streamsQuiet(static fn(): array => Scope::open(static function (Scope $scope) use ($server, $release): array {
                Process::$source = static fn(): int => 1;
                $streams = new Streams(new SystemClock());
                $waiting = $scope->spawn(streamsCaught(streamsAsk($streams, $server, 1, 'a.example')));

                while ($server->asked === []) {
                    Task::sleep(0.001);
                }

                Process::$source = static fn(): int => 2;
                $second = streamsAsk($streams, $server, 2, 'b.example')();
                $release->wake();
                $first = $waiting->await();
                $third = streamsAsk($streams, $server, 3, 'c.example')();

                return [$first, $second, $third, count(Inherited::$held), $server->connections, array_map(static fn(Query $query): string => "{$query->connection} {$query->name}", $server->asked)];
            })),
        );
    });

    expect($seen)->toBe([[Lost::class, [2, 'b.example', '192.0.2.2'], [3, 'c.example', '192.0.2.3'], 1, 2, ['1 a.example', '2 b.example', '2 c.example']], []]);
})->with(Backends::runners());

it('lets a task waiting for its reply on the connection it inherited take it after another copied task lost that connection', function (Closure $run): void {
    $seen = $run(static function (): array {
        $release = new Condition();

        return NameServer::serve(
            static fn(Query $query): Closure|string => $query->name !== 'a.example' ? streamsAnswers($query) : static function (Connection $connection) use ($query, $release): void {
                $release->wait();
                $connection->write(pack('n', strlen(streamsAnswers($query))) . streamsAnswers($query));
            },
            static fn(NameServer $server): array => streamsQuiet(static fn(): array => Scope::open(static function (Scope $scope) use ($server, $release): array {
                Process::$source = static fn(): int => 1;
                $streams = new Streams(new SystemClock());
                $waiting = $scope->spawn(streamsAsk($streams, $server, 1, 'a.example'));

                while ($server->asked === []) {
                    Task::sleep(0.001);
                }

                Process::$source = static fn(): int => 2;
                $second = streamsAsk($streams, $server, 2, 'b.example')();
                $inherited = Inherited::$held[0] ?? null;

                if (!$inherited instanceof Connection) {
                    return [];
                }

                $lose = Closure::bind(static fn(Streams $streams, string $server, Connection $connection): mixed => $streams->lose($server, $connection), null, Streams::class);
                $lose($streams, '127.0.0.1#' . $server->port, $inherited);
                $release->wake();

                return [$waiting->await(), $second, count(Inherited::$held), $streams->partial()];
            })),
        );
    });

    expect($seen)->toBe([[[1, 'a.example', '192.0.2.1'], [2, 'b.example', '192.0.2.2'], 1, 0], []]);
})->with(Backends::runners());

it('sets aside what a connect begun before the process ID changed made, and sends that task\'s query on a connection made after', function (Closure $run): void {
    $seen = $run(static fn(): array => NameServer::serve(
        streamsAnswers(...),
        static fn(NameServer $server): array => streamsQuiet(static fn(): array => Scope::open(static function (Scope $scope) use ($server): array {
            $operations = Loop::strand()?->loop->operations();

            if (!$operations instanceof ScriptedOperations) {
                return [];
            }

            Process::$source = static fn(): int => 1;
            $streams = new Streams(new SystemClock());
            $connecting = $scope->spawn(streamsAsk($streams, $server, 1, 'a.example', address: '192.0.2.9'));

            while ($operations->dialled === []) {
                Task::pass();
            }

            Process::$source = static fn(): int => 2;
            $after = $scope->spawn(streamsAsk($streams, $server, 2, 'b.example', address: '192.0.2.9'));
            $replies = [$connecting->await(), $after->await()];
            $asked = array_map(static fn(Query $query): string => "{$query->connection} {$query->name}", $server->asked);
            sort($asked);

            return [...$replies, count(Inherited::$held), count($operations->dialled), $server->connections, $asked];
        })),
    ));

    expect($seen)->toBe([[[1, 'a.example', '192.0.2.1'], [2, 'b.example', '192.0.2.2'], 1, 2, 2, ['2 a.example', '2 b.example']], []]);
})->with(Scripted::runners(['192.0.2.9' => Scripted::after(0.05, '127.0.0.1')]));

it('takes the process ID from getmypid() when no source is set', function (): void {
    expect(Process::id())->toBe(getmypid());
});
