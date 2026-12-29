<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Io;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Decoder;
use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\Internal\Http2\Session;
use PsrComponents\Http\Client\Internal\Http2\Setting;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Oversized;
use PsrComponents\Http\Client\Internal\Unprocessed;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Responses;
use PsrComponents\Http\Client\Tests\Fixtures\BlockingStream;
use PsrComponents\Http\Client\Tests\Fixtures\FailingStreams;
use PsrComponents\Http\Client\Tests\Fixtures\WaitingStream;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

/** @return array{Session, Connection, resource} */
function socketSession(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

    if ($pair === false) {
        throw new RuntimeException('no socket pair');
    }

    stream_set_blocking($pair[0], false);
    $connection = new Connection('http://example.test:80', $pair[0], '2');

    return [new Session($connection), $connection, $pair[1]];
}

function sessionClient(Session $session): ClientInterface
{
    return new class ($session) implements ClientInterface {
        public function __construct(private readonly Session $session) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            sessionSend($this->session, 0.05);

            return new Response();
        }
    };
}

function sessionSend(Session $session, float $timeout, ?Closure $body = null, string $method = 'GET'): Throwable|array
{
    try {
        return $session->send([[':method', $method], [':scheme', 'http'], [':authority', 'example.test'], [':path', '/']], $body ?? static fn(): ?string => null, false, Deadline::in($timeout), static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null));
    } catch (Throwable $error) {
        return $error;
    }
}

it('breaks the session when a frame cannot be written', function (): void {
    [$session, $connection, $peer] = socketSession();
    fclose($peer);
    $result = Tasks::run(static fn(): Throwable|array => sessionSend($session, 1));

    expect($result)->toBeInstanceOf(Failure::class)
        ->and($result instanceof Failure ? [$result->failure, $result->sent, $result->stale] : [])->toBe([NetworkFailure::Closed, false, true])
        ->and($session->closed())->toBeTrue()
        ->and($connection->reusable)->toBeFalse();
});

it('reports an idle session dead when it cannot answer the server', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::ping('12345678'));
    stream_socket_shutdown($peer, STREAM_SHUT_RD);
    fclose($peer);

    expect(Tasks::run(static fn(): bool => $session->alive()))->toBeFalse()
        ->and($session->closed())->toBeTrue();
});

it('times out streams queued behind a blocked frame without breaking the session', function (): void {
    [$session, $connection, $peer] = socketSession();
    fwrite($peer, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    $results = Tasks::run(static function () use ($session): array {
        $results = [];
        Tasks::spawn(static function () use ($session, &$results): void {
            $results['reader'] = sessionSend($session, 0.3);
        });
        Tasks::spawn(static function () use ($session, &$results): void {
            Task::sleep(0.05);
            $sent = 0;
            $results['writer'] = sessionSend($session, 1, static function () use (&$sent): ?string {
                return $sent++ < 256 ? str_repeat('w', 65_536) : null;
            }, 'POST');
        });
        Tasks::spawn(static function () use ($session, &$results): void {
            Task::sleep(0.1);
            $results['queued'] = sessionSend($session, 0.1);
        });

        while (count($results) < 3) {
            Task::sleep(0.01);
        }

        return $results;
    });

    expect(array_map(static fn(Throwable|array $result): ?NetworkFailure => $result instanceof Failure ? $result->failure : null, $results))
        ->toEqual(['queued' => NetworkFailure::Timeout, 'reader' => NetworkFailure::Timeout, 'writer' => NetworkFailure::Timeout])
        ->and($session->closed())->toBeFalse()
        ->and($connection->reusable)->toBeTrue();
});

it('reads a response and answers a PING while another stream waits for the socket', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    $results = Tasks::run(static function () use ($session, $peer): array {
        $results = [];
        Tasks::spawn(static function () use ($session, &$results): void {
            $result = sessionSend($session, 0.3);
            $results['reader'] = [$result, $session->closed()];
        });
        Tasks::spawn(static function () use ($session, &$results): void {
            Task::sleep(0.05);
            $sent = 0;
            $results['writer'] = sessionSend($session, 0.6, static function () use (&$sent): ?string {
                return $sent++ < 256 ? str_repeat('w', 65_536) : null;
            }, 'POST');
        });
        Tasks::spawn(static function () use ($peer, &$results): void {
            Task::sleep(0.15);
            fwrite($peer, H2::response(1, 200) . H2::ping('blocked!'));
            $results['peer'] = [];
        });

        while (count($results) < 3) {
            Task::sleep(0.01);
        }

        return $results;
    });

    expect($results['reader'][0])->toBeArray()
        ->and($results['reader'][1])->toBeFalse();
});

it('keeps no response body once a stream has finished', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings() . H2::response(1, 200, [], str_repeat('b', 1000)));
    $sink = Tasks::run(static function () use ($session): ?WeakReference {
        $result = sessionSend($session, 1);

        return is_array($result) ? WeakReference::create($result[2]) : null;
    });
    gc_collect_cycles();

    expect($sink)->toBeInstanceOf(WeakReference::class)
        ->and($sink?->get())->toBeNull()
        ->and($session->closed())->toBeFalse();
});

it('refuses a stream on a session that has broken, as not sent', function (): void {
    [$session, , $peer] = socketSession();
    fclose($peer);
    $alive = $session->alive();
    $result = Tasks::run(static fn(): Throwable|array => sessionSend($session, 1));

    expect($alive)->toBeFalse()
        ->and($result instanceof Failure ? [$result->failure, $result->sent, $result->stale] : $result)->toBe([NetworkFailure::Closed, false, true]);
});

it('reports a stream started after a GOAWAY as unprocessed', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::goaway(0));
    $alive = $session->alive();
    $result = Tasks::run(static fn(): Throwable|array => sessionSend($session, 1));

    expect($alive)->toBeFalse()
        ->and($result)->toBeInstanceOf(Unprocessed::class);
});

it('fails a stream at its timeout while the server floods the connection', function (): void {
    [$session, , $peer] = socketSession();
    $flood = proc_open([PHP_BINARY, '-r', '$s = fopen("php://fd/3", "w"); $f = str_repeat("\x00\x00\x00\xfa\x00\x00\x00\x00\x00", 10000); $end = microtime(true) + 3; while (microtime(true) < $end && @fwrite($s, $f)) {}'], [3 => $peer], $pipes);
    $start = hrtime(true);
    $result = Tasks::run(static fn(): Throwable|array => sessionSend($session, 0.3));
    $elapsed = (float) (hrtime(true) - $start) / 1e9;

    if (is_resource($flood)) {
        proc_terminate($flood);
        proc_close($flood);
    }

    expect($result instanceof Failure ? $result->failure : $result)->toBe(NetworkFailure::Timeout)
        ->and($result instanceof Failure ? $result->getPrevious() : null)->toBeInstanceOf(Failure::class)
        ->and($elapsed)->toBeLessThan(1.0);
});

it('fails a stream that times out behind a blocked frame alone', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    stream_set_blocking($peer, false);
    $results = Tasks::run(static function () use ($session, $peer): array {
        $results = [];
        Tasks::spawn(static function () use ($session, &$results): void {
            $results['timed out'] = sessionSend($session, 0.3);
        });
        Tasks::spawn(static function () use ($session, &$results): void {
            Task::sleep(0.05);
            $sent = 0;
            $results['writer'] = sessionSend($session, 3, static function () use (&$sent): ?string {
                return $sent++ < 64 ? str_repeat('w', 65_536) : null;
            }, 'POST');
        });
        Task::sleep(0.4);
        $received = 0;
        $responded = false;
        $start = hrtime(true);

        while (count($results) < 2 && hrtime(true) - $start < 4_000_000_000) {
            Io::readable($peer, 0.05);
            $received += strlen((string) fread($peer, 1_048_576));

            if (!$responded && $received >= 4_194_304) {
                fwrite($peer, H2::response(3, 200, [], 'done'));
                $responded = true;
            }
        }

        return $results;
    });

    expect($results['timed out'] instanceof Failure ? $results['timed out']->failure : $results['timed out'])->toBe(NetworkFailure::Timeout)
        ->and($results['writer'])->toBeArray()
        ->and($session->closed())->toBeFalse();
});

/** @return list<int> */
function headersIn(string $written): array
{
    $offset = str_starts_with($written, Session::PREFACE) ? 24 : 0;
    $streams = [];

    while (($frame = new Frames()->decode($written, $offset, 16_384)) instanceof Frame) {
        if ($frame->type === FrameType::Headers) {
            $streams[] = $frame->stream;
        }
    }

    return $streams;
}

it('writes the HEADERS of requests started together on one connection in two writes, the first request\'s alone and the rest together', function (Closure $send, bool $inTask): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, STREAM_IPPROTO_IP);

    if ($pair === false) {
        throw new RuntimeException('no socket pair');
    }

    [$socket, $peer] = $pair;
    stream_set_blocking($socket, false);
    stream_set_blocking($peer, false);
    $client = sessionClient(new Session(new Connection('http://example.test:80', $socket, '2')));
    $requests = [new Request('GET', 'http://example.test/'), new Request('GET', 'http://example.test/'), new Request('GET', 'http://example.test/')];
    $inTask ? Tasks::run(static fn(): mixed => $send($client, $requests)) : $send($client, $requests);
    $writes = [];

    while (($datagram = (string) fread($peer, 65_536)) !== '') {
        $writes[] = headersIn($datagram);
    }

    expect(array_values(array_filter($writes)))->toBe([[1], [3, 5]]);
})->with([
    'through Client::concurrently()' => [static fn(ClientInterface $client, array $requests): Responses => Client::concurrently($client, $requests, 3)],
    'through Scope::all() over sendRequest()' => [static fn(ClientInterface $client, array $requests): array => Scope::all(array_map(static fn(RequestInterface $request): Closure => static fn(): ResponseInterface => $client->sendRequest($request), $requests))],
])->with(['outside any task' => false, 'inside the caller\'s task' => true]);

it('writes the HEADERS of a request before another ready task gets a turn when no other stream is open on the connection', function (bool $after): void {
    [$session, , $peer] = socketSession();
    stream_set_blocking($peer, false);
    $seen = Tasks::run(static function () use ($session, $peer, $after): array {
        if ($after) {
            fwrite($peer, H2::settings() . H2::response(1, 200));
            sessionSend($session, 1);
            fread($peer, 65_536);
        }

        $seen = null;
        Tasks::spawn(static function () use ($peer, &$seen): void {
            $seen = headersIn((string) fread($peer, 65_536));
        });
        sessionSend($session, 0.05);

        return [$seen, $session->streams()];
    });

    expect($seen)->toBe([[$after ? 3 : 1], 0]);
})->with(['on its own' => false, 'after an earlier request on the connection has returned' => true]);

it('resets once a request cancelled while it gives up its turn after queueing its HEADERS, and leaves the session to the requests after it', function (): void {
    [$session, $connection, $peer] = socketSession();
    stream_set_blocking($peer, false);
    $results = Tasks::run(static function () use ($session, $peer): array {
        $results = [];
        Tasks::spawn(static function () use ($session, &$results): void {
            $results['first'] = sessionSend($session, 1);
        });
        $second = Tasks::spawn(static function () use ($session, &$results): void {
            $results['second'] = sessionSend($session, 1);
        });
        Tasks::spawn(static function () use ($peer, $second, &$results): void {
            $results['written before the cancel'] = headersIn((string) fread($peer, 65_536));
            $second->cancel();
        });

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        fwrite($peer, H2::settings() . H2::response(1, 200) . H2::response(5, 200));
        $results['third'] = sessionSend($session, 1);

        while (count($results) < 4) {
            Task::sleep(0.01);
        }

        return $results;
    });
    $written = (string) stream_get_contents($peer);
    $offset = 0;
    $frames = [];

    while (($frame = new Frames()->decode($written, $offset, 16_384)) instanceof Frame) {
        if ($frame->type === FrameType::Headers || $frame->type === FrameType::RstStream) {
            $frames[] = [$frame->type, $frame->stream];
        }
    }

    expect($results['written before the cancel'])->toBe([1])
        ->and($results['second'])->toBeInstanceOf(Cancelled::class)
        ->and(is_array($results['first']) ? $results['first'][0] : $results['first'])->toBe(200)
        ->and(is_array($results['third']) ? $results['third'][0] : $results['third'])->toBe(200)
        ->and($frames)->toBe([[FrameType::Headers, 3], [FrameType::RstStream, 3], [FrameType::Headers, 5]])
        ->and($session->streams())->toBe(0)
        ->and($session->closed())->toBeFalse()
        ->and($connection->reusable)->toBeTrue();
});

it('refuses to open a stream whose header fields exceed the SETTINGS_MAX_HEADER_LIST_SIZE of the server, and sends none of it', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings([Setting::MaxHeaderListSize->value => 180]));
    [$alive, $small, $large] = Tasks::run(static function () use ($session): array {
        $alive = $session->alive();

        try {
            $session->send([[':method', 'GET'], [':scheme', 'http'], [':authority', 'example.test'], [':path', '/'], ['x-large', str_repeat('x', 10)]], static fn(): ?string => null, false, Deadline::in(1), static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null));
        } catch (Oversized $error) {
            return [$alive, null, $error->getMessage()];
        }

        return [$alive, 'sent', null];
    });
    stream_set_blocking($peer, false);
    $written = substr((string) stream_get_contents($peer), 24);
    $types = [];

    for ($offset = 0; $offset + 9 <= strlen($written); $offset += 9 + (unpack('N', "\0" . substr($written, $offset, 3))[1] ?? 0)) {
        $types[] = ord($written[$offset + 3]);
    }

    expect($alive)->toBeTrue()
        ->and($small)->toBeNull()
        ->and($large)->toBe('its header fields take 226 bytes counted as the server counts them (each name and value plus 32), above the 180 bytes the server accepts in SETTINGS_MAX_HEADER_LIST_SIZE. Send fewer or shorter headers')
        ->and($types)->not->toContain(FrameType::Headers->value)
        ->and($session->closed())->toBeFalse();
});

it('hands the read to a parked request when the reader is cancelled', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    $results = Tasks::run(static function () use ($session, $peer): array {
        $results = [];
        $reader = Tasks::spawn(static function () use ($session, &$results): void {
            $results['reader'] = sessionSend($session, 5);
        });
        Tasks::spawn(static function () use ($session, &$results): void {
            Task::sleep(0.02);
            $results['parked'] = sessionSend($session, 5);
        });
        Task::sleep(0.05);
        $reader->cancel();
        Task::sleep(0.05);
        fwrite($peer, H2::response(3, 200));

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        return $results;
    });

    expect($results['reader'])->toBeInstanceOf(Cancelled::class)
        ->and($results['parked'])->toBeArray()
        ->and($session->closed())->toBeFalse();
});

it('fails its reader and a parked request as Closed when the connection is closed under them', function (): void {
    [$session, $connection, $peer] = socketSession();
    fwrite($peer, H2::settings());
    $results = Tasks::run(static function () use ($session, $connection): array {
        $results = [];
        Tasks::spawn(static function () use ($session, &$results): void {
            $results['reader'] = sessionSend($session, 5);
        });
        Tasks::spawn(static function () use ($session, &$results): void {
            Task::sleep(0.02);
            $results['parked'] = sessionSend($session, 5);
        });
        $until = hrtime(true) + 5_000_000_000;

        while ($session->streams() < 2 && hrtime(true) < $until) {
            Task::sleep(0.001);
        }

        Task::pass();
        $connection->close();

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        return $results;
    });
    $seen = [];

    foreach (['reader', 'parked'] as $task) {
        $result = $results[$task] ?? null;
        $seen[$task] = $result instanceof Failure ? [$result::class, $result->failure, $result->sent] : [get_debug_type($result), null, null];
    }

    expect($seen)
        ->toBe(['reader' => [Failure::class, NetworkFailure::Closed, true], 'parked' => [Failure::class, NetworkFailure::Closed, true]])
        ->and($session->closed())->toBeTrue();
});

it('resets the stream of a request whose task is torn down', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings());

    expect(static fn() => Tasks::run(static function () use ($session): void {
        Scope::open(static function (Scope $scope) use ($session): void {
            $scope->spawn(static fn(): Throwable|array => sessionSend($session, 5));
            Task::sleep(0.02);
            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class);
    stream_set_blocking($peer, false);
    $written = substr((string) fread($peer, 65_536), 24);
    $offset = 0;
    $resets = [];

    while (($frame = new Frames()->decode($written, $offset, 16_384)) instanceof Frame) {
        if ($frame->type === FrameType::RstStream) {
            $resets[] = [$frame->stream, Frames::parseRst($frame)];
        }
    }

    expect($resets)->toBe([[1, ErrorCode::Cancel]])
        ->and($session->streams())->toBe(0);
});

/**
 * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
 * @return array{int, string}|Throwable
 */
function sessionStore(Session $session, Closure $sinkFor, float $timeout): array|Throwable
{
    try {
        [$status, , $sink] = $session->send([[':method', 'GET'], [':scheme', 'http'], [':authority', 'example.test'], [':path', '/']], static fn(): ?string => null, false, Deadline::in($timeout), $sinkFor);

        return [$status, (string) $sink->finish()];
    } catch (Throwable $error) {
        return $error;
    }
}

/**
 * @param resource $peer
 * @return list<array{int, ErrorCode|int}>
 */
function peerResets($peer): array
{
    stream_set_blocking($peer, false);
    $written = substr((string) stream_get_contents($peer), 24);
    $offset = 0;
    $resets = [];

    while (($frame = new Frames()->decode($written, $offset, 16_384)) instanceof Frame) {
        if ($frame->type === FrameType::RstStream) {
            $resets[] = [$frame->stream, Frames::parseRst($frame)];
        }
    }

    return $resets;
}

/** @return list<mixed> */
function unstoredOutcome(mixed $result): array
{
    return $result instanceof Failure ? [$result::class, $result->failure, $result->sent, $result->getMessage()] : [get_debug_type($result), $result];
}

it('fails a parked request as Closed when the reader is cancelled while it stores that request\'s body, and hands the frames behind it to the next reader', function (Closure $sinkFor): void {
    [$session, , $peer] = socketSession();
    $writing = new Condition();
    $results = Tasks::run(static function () use ($session, $peer, $writing, $sinkFor): array {
        $results = [];
        $reader = Tasks::spawn(static function () use ($session, &$results): void {
            $results[1] = sessionStore($session, static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null), 1);
        });
        Tasks::spawn(static function () use ($session, $writing, $sinkFor, &$results): void {
            Task::sleep(0.01);
            $results[3] = sessionStore($session, $sinkFor($writing), 1);
        });
        Tasks::spawn(static function () use ($session, &$results): void {
            Task::sleep(0.02);
            $results[5] = sessionStore($session, static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null), 1);
        });
        Task::sleep(0.05);
        fwrite($peer, H2::settings() . H2::headers(3, [[':status', '200'], ['content-length', '6']]) . H2::data(3, 'abc', false) . H2::data(3, 'def', true) . H2::response(5, 200, [], 'xyz'));
        $writing->wait();
        $reader->cancel();

        while (count($results) < 3) {
            Task::sleep(0.01);
        }

        return $results;
    });

    expect($results[1])->toBeInstanceOf(Cancelled::class)
        ->and(unstoredOutcome($results[3]))->toBe([Failure::class, NetworkFailure::Closed, true, 'the response body could not be stored because the task storing it for the shared connection was cancelled'])
        ->and($results[5])->toBe([200, 'xyz'])
        ->and(peerResets($peer))->toBe([[3, ErrorCode::Cancel], [1, ErrorCode::Cancel]]);
})->with([
    'while it writes the body' => [static fn(Condition $writing): Closure => WaitingStream::sinkFor(1.0, $writing)],
    'while it opens the stream for the body' => [static fn(Condition $opening): Closure => WaitingStream::sinkOpenedAfter(1.0, $opening)],
]);

it('fails a parked request as Closed, not with the rest of its body, when the reader is cancelled while it stores part of that body', function (): void {
    [$session, , $peer] = socketSession();
    $writing = new Condition();
    $results = Tasks::run(static function () use ($session, $peer, $writing): array {
        $results = [];
        $reader = Tasks::spawn(static function () use ($session, &$results): void {
            $results[1] = sessionStore($session, static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null), 2);
        });
        Tasks::spawn(static function () use ($session, $writing, &$results): void {
            Task::sleep(0.01);
            $results[3] = sessionStore($session, WaitingStream::sinkFor(0.2, $writing), 2);
        });
        Task::sleep(0.05);
        fwrite($peer, H2::settings() . H2::headers(3, [[':status', '200'], ['content-length', '6']]) . H2::data(3, 'abc', false));
        $writing->wait();
        $reader->cancel();
        Task::sleep(0.05);
        fwrite($peer, H2::data(3, 'def', true));

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        return $results;
    });

    expect($results[1])->toBeInstanceOf(Cancelled::class)
        ->and(unstoredOutcome($results[3]))->toBe([Failure::class, NetworkFailure::Closed, true, 'the response body could not be stored because the task storing it for the shared connection was cancelled'])
        ->and(peerResets($peer))->toBe([[3, ErrorCode::Cancel], [1, ErrorCode::Cancel]]);
});

it('throws Cancelled to a reader cancelled while it stores its own response body, and resets its stream once', function (): void {
    [$session, , $peer] = socketSession();
    $writing = new Condition();
    $result = Tasks::run(static function () use ($session, $peer, $writing): mixed {
        $result = null;
        $reader = Tasks::spawn(static function () use ($session, $writing, &$result): void {
            $result = sessionStore($session, WaitingStream::sinkFor(1.0, $writing), 1);
        });
        Task::sleep(0.02);
        fwrite($peer, H2::settings() . H2::headers(1, [[':status', '200'], ['content-length', '6']]) . H2::data(1, 'abc', false));
        $writing->wait();
        $reader->cancel();

        while ($result === null) {
            Task::sleep(0.01);
        }

        return $result;
    });

    expect($result)->toBeInstanceOf(Cancelled::class)
        ->and(peerResets($peer))->toBe([[1, ErrorCode::Cancel]]);
});

it('hands the frames behind it, whole, to the next reader when the reader is cancelled at the pass it makes for the bytes it stored', function (): void {
    [$session, $connection, $peer] = socketSession();
    $stored = 50_331_648;
    $body = str_repeat('a', $stored);
    $bytes = H2::settings() . H2::headers(3, [[':status', '200']]) . H2::data(3, (string) gzencode($body)) . H2::response(1, 200, [], 'one');
    $storing = false;
    $sink = static function () use (&$storing, $connection): BodySink {
        return BodySink::open(new FailingStreams(static function (string $filename, string $mode) use (&$storing): StreamInterface {
            return new BlockingStream(new HttpFactory()->createStreamFromFile($filename, $mode), 0, static function () use (&$storing): void {
                $storing = true;
            });
        }), null, null, Decoder::for('gzip'), $connection->budget);
    };
    $results = Tasks::run(static function () use ($session, $peer, $bytes, $sink, &$storing): array {
        $results = [];
        $reader = Tasks::spawn(static function () use ($session, &$results): void {
            $results[1] = sessionStore($session, static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null), 5);
        });
        Tasks::spawn(static function () use ($session, $sink, &$results): void {
            Task::sleep(0.01);
            $results[3] = sessionStore($session, $sink, 5);
        });
        Task::sleep(0.05);
        Tasks::spawn(static function () use ($reader, &$storing): void {
            while (!$storing) {
                Task::pass();
            }

            $reader->cancel();
        });
        stream_set_blocking($peer, false);

        while ($bytes !== '' && count($results) < 2) {
            $bytes = substr($bytes, (int) fwrite($peer, $bytes));
            Io::writable($peer, 0.1);
        }

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        return $results;
    });
    $parked = $results[3];

    expect($results[1])->toBeInstanceOf(Cancelled::class)
        ->and(is_array($parked) ? [$parked[0], strlen($parked[1]), md5($parked[1])] : $parked)->toBe([200, $stored, md5($body)])
        ->and(peerResets($peer))->toBe([[1, ErrorCode::Cancel]]);
});
