<?php

declare(strict_types=1);

use Io\Poll\Context;
use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Internal\Endpoint;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Internal\SelectDriver;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\ProbeDriver;
use PsrComponents\Async\Tests\Support\Sockets;

it('leaves an adopted stream non-blocking and reports both names', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    expect($listener)->not->toBeFalse();
    $address = (string) stream_socket_get_name($listener, false);
    $client = stream_socket_client("tcp://{$address}");
    $server = stream_socket_accept($listener, 5);
    expect($client)->not->toBeFalse()->and($server)->not->toBeFalse();
    stream_set_blocking($client, true);

    $socket = new StreamOperations()->adopt($client);

    expect(stream_get_meta_data($client)['blocked'])->toBeFalse()
        ->and($socket->remote)->toBe($address)
        ->and($socket->local)->toBe(stream_socket_get_name($server, true))
        ->and($socket->stream)->toBe($client);

    fclose($server);
    fclose($listener);
});

it('names neither end of a Unix socket pair', function (): void {
    [$a] = Pairs::sockets();
    $socket = new StreamOperations()->adopt($a);

    expect($socket->local)->toBe('')->and($socket->remote)->toBe('');
});

it('hands out one operations object for each driver', function (): void {
    foreach ([new SelectDriver(), new PollDriver(), new ProbeDriver()] as $driver) {
        expect($driver->operations())->toBeInstanceOf(StreamOperations::class)->toBe($driver->operations());
    }

    $loop = new Loop(null, null, 100_000_000, backend: Backend::Select);
    expect($loop->operations())->toBeInstanceOf(StreamOperations::class)->toBe($loop->operations());
});

it('words a failed connect by the system it runs on', function (string $family, ?string $answer): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    expect($listener)->not->toBeFalse();
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
    fclose($listener);

    $answers = new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static function () use ($family, $port): array {
        try {
            new StreamOperations($family)->connect(Loop::strand() ?? throw new LogicException('no task'), Endpoint::tcp('127.0.0.1', $port, 'address'), null);
        } catch (ConnectFailed $failed) {
            return $failed->answers;
        }

        return [];
    });

    expect(array_keys($answers))->toBe(['127.0.0.1']);

    if ($answer === null) {
        expect($answers['127.0.0.1'])->not->toBe('')->not->toBe('refused or unreachable');
    } else {
        expect($answers['127.0.0.1'])->toBe($answer);
    }
})->with(['Linux' => ['Linux', null], 'Darwin' => ['Darwin', 'refused or unreachable']]);

it('answers null from a TCP connect with a timeout of 0 whose handshake has not finished when it returns, as on macOS loopback, having closed what it opened', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 1]]));
    expect($listener)->not->toBeFalse();
    $address = (string) stream_socket_get_name($listener, false);
    $port = (int) substr((string) strrchr($address, ':'), 1);
    $queued = stream_socket_client("tcp://{$address}", $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
    $ready = [$listener];
    $write = null;
    $except = null;
    expect($queued)->not->toBeFalse()->and(stream_select($ready, $write, $except, 5))->toBe(1);
    $attempts = 0;

    do {
        ++$attempts;
        $open = count(get_resources('stream'));
        $socket = new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static fn(): mixed => new StreamOperations()->connect(Loop::strand() ?? throw new LogicException('no task'), Endpoint::tcp('127.0.0.1', $port, 'address'), 0));
        $socket?->close();
    } while ($socket !== null && $attempts < 5);

    expect($socket)->toBeNull()->and(count(get_resources('stream')))->toBe($open);

    fclose($queued);
    fclose($listener);
})->skip(PHP_OS_FAMILY !== 'Darwin', 'only macOS loopback leaves a connect unfinished when it returns');

it('answers null from a TCP connect whose deadline had passed when it first looked, whatever the system had made of it by then, having closed what it opened', function (Closure $run): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    expect($listener)->not->toBeFalse();
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
    gc_collect_cycles();
    $open = count(get_resources('stream'));

    $socket = $run(static fn(): mixed => new StreamOperations()->connect(Loop::strand() ?? throw new LogicException('no task'), Endpoint::tcp('127.0.0.1', $port, 'address'), hrtime(true)));

    expect($socket)->toBeNull()->and(count(get_resources('stream')))->toBe($open);

    fclose($listener);
})->with(Backends::runners());

it('answers a connect with a timeout of 0 that finished when it returned with its socket', function (string $kind): void {
    if ($kind === 'tcp' && PHP_OS_FAMILY !== 'Linux') {
        $this->markTestSkipped('only Linux loopback finishes a TCP connect when it returns');
    }

    $path = Carriers::path();
    $listener = stream_socket_server($kind === 'unix' ? "unix://{$path}" : 'tcp://127.0.0.1:0');
    expect($listener)->not->toBeFalse();
    $address = (string) stream_socket_get_name($listener, false);
    $to = $kind === 'unix' ? Endpoint::unix($path) : Endpoint::tcp('127.0.0.1', (int) substr((string) strrchr($address, ':'), 1), 'address');

    $socket = new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static fn(): mixed => new StreamOperations()->connect(Loop::strand() ?? throw new LogicException('no task'), $to, 0));
    $accepted = stream_socket_accept($listener, 1);

    expect($socket)->toBeInstanceOf(Socket::class)
        ->and($socket?->remote)->toBe($kind === 'unix' ? $path : $address)
        ->and($accepted)->not->toBeFalse();

    $socket?->close();
    fclose($listener);
    @unlink($path);
})->with(['unix' => ['unix'], 'tcp on Linux loopback' => ['tcp']]);

it('peeks once the length it wants has arrived, in three writes 5 ms apart, and leaves every byte for the next read', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$near, $far] = Pairs::tcp();
        $operations = new StreamOperations();
        $socket = $operations->adopt($near);
        $scope->spawn(static function () use ($far): void {
            foreach (['abc', 'def', 'ghi'] as $part) {
                Task::sleep(0.005);
                fwrite($far, $part);
            }
        });
        $peeked = $operations->peek(Loop::strand() ?? throw new LogicException('no task'), $socket, 9, hrtime(true) + 1_000_000_000);

        return [$peeked, $operations->read(Loop::strand() ?? throw new LogicException('no task'), $socket, 100, null)];
    }, timeout: 2));

    expect($seen)->toBe(['abcdefghi', 'abcdefghi']);
})->with(Backends::runners());

it('answers a peek with null at its deadline, and keeps what had arrived', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$near, $far] = Pairs::tcp();
        $operations = new StreamOperations();
        $socket = $operations->adopt($near);
        $strand = Loop::strand() ?? throw new LogicException('no task');
        $began = hrtime(true);
        $empty = $operations->peek($strand, $socket, 5, hrtime(true) + 30_000_000);
        $emptyElapsed = hrtime(true) - $began;
        fwrite($far, 'abc');
        $began = hrtime(true);
        $partial = $operations->peek($strand, $socket, 5, hrtime(true) + 30_000_000);
        $partialElapsed = hrtime(true) - $began;

        return [$empty, $emptyElapsed >= 30_000_000, $partial, $partialElapsed >= 30_000_000, $partialElapsed < 1_000_000_000, $operations->read($strand, $socket, 100, null)];
    });

    expect($seen)->toBe([null, true, null, true, true, 'abc']);
})->with(Backends::runners());

it('peeks what is there or nothing with a deadline of 0', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$near, $far] = Pairs::tcp();
        $operations = new StreamOperations();
        $socket = $operations->adopt($near);
        $strand = Loop::strand() ?? throw new LogicException('no task');
        $seen = [$operations->peek($strand, $socket, 3, 0)];
        fwrite($far, 'ab');
        expect(Sockets::arrived($near, 'ab'))->toBeTrue();
        $seen[] = $operations->peek($strand, $socket, 3, 0);
        fwrite($far, 'c');
        expect(Sockets::arrived($near, 'abc'))->toBeTrue();
        $seen[] = $operations->peek($strand, $socket, 3, 0);

        return $seen;
    });

    expect($seen)->toBe([null, null, 'abc']);
})->with(Backends::runners());

it('peeks \'\' from a stream that ended with nothing waiting', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$near, $far] = Pairs::tcp();
        $operations = new StreamOperations();
        $socket = $operations->adopt($near);
        fclose($far);

        return [$operations->peek(Loop::strand() ?? throw new LogicException('no task'), $socket, 5, null)];
    });

    expect($seen)->toBe(['']);
})->with(Backends::runners());

it('throws ConnectionLost from a peek on a connection its peer reset', function (Closure $run): void {
    $lost = $run(static function (): ?ConnectionLost {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        expect($listener)->not->toBeFalse();
        $client = stream_socket_client('tcp://' . stream_socket_get_name($listener, false));
        $server = stream_socket_accept($listener, 1);
        expect($client)->not->toBeFalse()->and($server)->not->toBeFalse();
        $operations = new StreamOperations();
        $socket = $operations->adopt($server);
        fwrite($server, 'never read');
        expect(Sockets::arrived($client, 'never read'))->toBeTrue();
        fclose($client);
        fclose($listener);

        try {
            $operations->peek(Loop::strand() ?? throw new LogicException('no task'), $socket, 5, hrtime(true) + 1_000_000_000);
        } catch (ConnectionLost $lost) {
            return $lost;
        }

        return null;
    });

    expect($lost)->toBeInstanceOf(ConnectionLost::class)->and($lost?->cut)->toBeFalse();
})->with(Backends::runners());

it('takes a datagram already waiting when a receive\'s deadline passed before it looked, and answers null after it', function (Closure $run): void {
    $seen = $run(static function (): array {
        $via = new StreamOperations();
        $strand = Loop::strand() ?? throw new LogicException('no task');
        $a = $via->bind(Endpoint::udp('127.0.0.1', 0, 'host', any: true), false);
        $b = $via->bind(Endpoint::udp('127.0.0.1', 0, 'host', any: true), false);
        $via->send($strand, $a, 'late', Endpoint::peer($b->local), null);
        $arrived = Sockets::arrived($b->stream, 'late');
        $past = hrtime(true) - 1;
        $seen = [$arrived, $via->receiveFrom($strand, $b, 65_535, $past, null)[0] ?? null, $via->receiveFrom($strand, $b, 65_535, $past, null)];
        $a->close();
        $b->close();

        return $seen;
    });

    expect($seen)->toBe([true, 'late', null]);
})->with(Backends::runners());


it('waits first after a read that had to wait, answering null at its deadline, and takes bytes already waiting when the deadline passed before it looked', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$near, $far] = Pairs::sockets();
        $operations = new StreamOperations();
        $socket = $operations->adopt($near);

        return Scope::open(static function (Scope $scope) use ($operations, $socket, $far): array {
            $first = $scope->spawn(static fn(): ?string => $operations->read(Loop::strand() ?? throw new LogicException('no task'), $socket, 4_096, null));
            Task::pass();
            fwrite($far, 'first');
            $seen = [$first->await()];
            $strand = Loop::strand() ?? throw new LogicException('no task');
            $began = hrtime(true);
            $seen[] = $operations->read($strand, $socket, 4_096, hrtime(true) + 20_000_000);
            $seen[] = hrtime(true) - $began >= 20_000_000;
            fwrite($far, 'late');
            $seen[] = Sockets::arrived($socket->stream, 'late');
            $past = hrtime(true) - 1;
            $seen[] = $operations->read($strand, $socket, 4_096, $past);
            $seen[] = $operations->read($strand, $socket, 4_096, $past);

            return $seen;
        });
    });

    expect($seen)->toBe(['first', null, true, true, 'late', null]);
})->with(Backends::runners());

it('waits first for a run of reads after a try that found nothing, a run that doubles with each such try up to 63, and tries first again once a try finds bytes or a read fills its limit', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$near, $far] = Pairs::sockets();
        $operations = new StreamOperations();
        $socket = $operations->adopt($near);

        return Scope::open(static function (Scope $scope) use ($operations, $socket, $far): array {
            $strand = Loop::strand() ?? throw new LogicException('no task');
            $answer = static function (string $bytes) use ($scope, $operations, $socket, $far): ?string {
                $reader = $scope->spawn(static fn(): ?string => $operations->read(Loop::strand() ?? throw new LogicException('no task'), $socket, 4, null));
                Task::pass();
                fwrite($far, $bytes);

                return $reader->await();
            };
            $state = static fn(): array => [$socket->waitsFirst, $socket->backoff];
            $seen = [$answer('a'), $state()];
            $seen[] = $answer('b');
            $seen[] = $state();
            $seen[] = $answer('c');
            $seen[] = $state();
            $seen[] = $operations->read($strand, $socket, 4, 0);
            $seen[] = $state();
            $socket->waitsFirst = 0;
            $socket->backoff = 40;
            $seen[] = $answer('d');
            $seen[] = $state();
            $seen[] = $answer('e');
            $seen[] = $state();
            fwrite($far, 'abcdef');
            Sockets::arrived($socket->stream, 'abcdef');
            $seen[] = $operations->read($strand, $socket, 4, null);
            $seen[] = $state();
            $seen[] = $operations->read($strand, $socket, 4, null);
            $seen[] = $state();

            return $seen;
        });
    });

    expect($seen)->toBe(['a', [1, 1], 'b', [0, 1], 'c', [3, 3], null, [3, 3], 'd', [63, 63], 'e', [62, 63], 'abcd', [0, 63], 'ef', [0, 0]]);
})->with(Backends::runners());

it('lets go of the poll context a driver of another process holds before it opens a socket', function (string $method): void {
    $operations = new StreamOperations();
    $listener = $operations->listen(Endpoint::tcp('127.0.0.1', 0, 'host', any: true), 16, false);
    $client = stream_socket_client('tcp://' . $listener->local);
    $driver = new PollDriver();
    [$a] = Pairs::sockets();
    $driver->watch($a, false, new stdClass());
    $context = fn(): ?Context => $this->context;
    $held = $context->call($driver) instanceof Context;
    (function (): void {
        $this->process = -1;
    })->call($driver);

    $opened = new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static fn(): ?Socket => match ($method) {
        'connect' => $operations->connect(Loop::strand() ?? throw new LogicException('no task'), Endpoint::tcp('127.0.0.1', (int) substr((string) strrchr($listener->local, ':'), 1), 'address'), null),
        'listen' => $operations->listen(Endpoint::tcp('127.0.0.1', 0, 'host', any: true), 16, false),
        'bind' => $operations->bind(Endpoint::udp('127.0.0.1', 0, 'host', any: true), false),
        'accept' => $operations->accept(Loop::strand() ?? throw new LogicException('no task'), $listener, 0),
    });

    expect($held)->toBeTrue()->and($context->call($driver))->toBeNull();

    $opened?->close();
    $listener->close();
    fclose($client);
})->with(['connect', 'listen', 'bind', 'accept']);
