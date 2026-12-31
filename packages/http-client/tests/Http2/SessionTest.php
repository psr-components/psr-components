<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Net\Certificate;
use PsrComponents\Async\Net\Connection as NetConnection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsServer;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Testing\Loopback;
use PsrComponents\Async\Tests\Support\Certificates as AsyncCertificates;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Tls as AsyncTls;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Decoder;
use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\Internal\Http2\Session;
use PsrComponents\Http\Client\Internal\Http2\Setting;
use PsrComponents\Http\Client\Internal\Http2\Stream;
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
use PsrComponents\Http\Client\Tests\Support\Loopbacks;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

/** @return array{Session, Connection, NetConnection} */
function socketSession(int $buffer = 65_536): array
{
    [$near, $peer] = Loopback::pair($buffer);
    $connection = new Connection('http://example.test:80', $near, '2');

    return [new Session($connection), $connection, $peer];
}

function peerArrived(NetConnection $peer): string
{
    $arrived = '';

    while (($bytes = $peer->read(timeout: 0)) !== null && $bytes !== '') {
        $arrived .= $bytes;
    }

    return $arrived;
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
    $peer->close();
    $result = Tasks::run(static fn(): Throwable|array => sessionSend($session, 1));

    expect($result)->toBeInstanceOf(Failure::class)
        ->and($result instanceof Failure ? [$result->failure, $result->sent, $result->stale] : [])->toBe([NetworkFailure::Closed, false, true])
        ->and($session->closed())->toBeTrue()
        ->and($connection->reusable)->toBeFalse();
});

it('reports an idle session dead when it cannot answer the server', function (): void {
    [$session, , $peer] = socketSession();
    $peer->write(H2::ping('12345678'));
    $peer->close();

    expect(Tasks::run(static fn(): bool => $session->alive()))->toBeFalse()
        ->and($session->closed())->toBeTrue();
});

it('times out streams queued behind a blocked frame without breaking the session', function (): void {
    [$session, $connection, $peer] = socketSession();
    $peer->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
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
    $peer->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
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
            $peer->write(H2::response(1, 200) . H2::ping('blocked!'));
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
    $peer->write(H2::settings() . H2::response(1, 200, [], str_repeat('b', 1000)));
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
    $peer->close();
    $alive = $session->alive();
    $result = Tasks::run(static fn(): Throwable|array => sessionSend($session, 1));

    expect($alive)->toBeFalse()
        ->and($result instanceof Failure ? [$result->failure, $result->sent, $result->stale] : $result)->toBe([NetworkFailure::Closed, false, true]);
});

it('reports a stream started after a GOAWAY as unprocessed', function (): void {
    [$session, , $peer] = socketSession();
    $peer->write(H2::goaway(0));
    $alive = $session->alive();
    $result = Tasks::run(static fn(): Throwable|array => sessionSend($session, 1));

    expect($alive)->toBeFalse()
        ->and($result)->toBeInstanceOf(Unprocessed::class);
});

it('fails a stream at its timeout while the server floods the connection', function (): void {
    [$session, , $peer] = socketSession();
    $start = hrtime(true);
    $result = Tasks::run(static function () use ($session, $peer): Throwable|array {
        Tasks::spawn(static function () use ($peer): void {
            $flood = str_repeat("\x00\x00\x00\xfa\x00\x00\x00\x00\x00", 10000);
            $end = hrtime(true) + 3_000_000_000;

            while (hrtime(true) < $end) {
                $peer->write($flood);
            }
        });

        return sessionSend($session, 0.3);
    });
    $elapsed = (float) (hrtime(true) - $start) / 1e9;

    expect($result instanceof Failure ? $result->failure : $result)->toBe(NetworkFailure::Timeout)
        ->and($result instanceof Failure ? $result->getPrevious() : null)->toBeInstanceOf(Failure::class)
        ->and($elapsed)->toBeLessThan(1.0);
});

it('fails a stream that times out behind a blocked frame alone', function (): void {
    [$session, , $peer] = socketSession();
    $peer->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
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
            $received += strlen((string) $peer->read(1_048_576, 0.05));

            if (!$responded && $received >= 4_194_304) {
                $peer->write(H2::response(3, 200, [], 'done'));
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
    stream_set_blocking($peer, false);
    $client = sessionClient(new Session(new Connection('http://example.test:80', Sockets::adopt($socket), '2')));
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
    $seen = Tasks::run(static function () use ($session, $peer, $after): array {
        if ($after) {
            $peer->write(H2::settings() . H2::response(1, 200));
            sessionSend($session, 1);
            $peer->read(65_536, 0);
        }

        $seen = null;
        Tasks::spawn(static function () use ($peer, &$seen): void {
            $seen = headersIn((string) $peer->read(65_536, 0));
        });
        sessionSend($session, 0.05);

        return [$seen, $session->streams()];
    });

    expect($seen)->toBe([[$after ? 3 : 1], 0]);
})->with(['on its own' => false, 'after an earlier request on the connection has returned' => true]);

it('resets once a request cancelled while it gives up its turn after queueing its HEADERS, and leaves the session to the requests after it', function (): void {
    [$session, $connection, $peer] = socketSession();
    $results = Tasks::run(static function () use ($session, $peer): array {
        $results = [];
        Tasks::spawn(static function () use ($session, &$results): void {
            $results['first'] = sessionSend($session, 1);
        });
        $second = Tasks::spawn(static function () use ($session, &$results): void {
            $results['second'] = sessionSend($session, 1);
        });
        Tasks::spawn(static function () use ($peer, $second, &$results): void {
            $results['written before the cancel'] = headersIn((string) $peer->read(65_536, 0));
            $second->cancel();
        });

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        $peer->write(H2::settings() . H2::response(1, 200) . H2::response(5, 200));
        $results['third'] = sessionSend($session, 1);

        while (count($results) < 4) {
            Task::sleep(0.01);
        }

        return $results;
    });
    $written = peerArrived($peer);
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
    $peer->write(H2::settings([Setting::MaxHeaderListSize->value => 180]));
    [$alive, $small, $large] = Tasks::run(static function () use ($session): array {
        $alive = $session->alive();

        try {
            $session->send([[':method', 'GET'], [':scheme', 'http'], [':authority', 'example.test'], [':path', '/'], ['x-large', str_repeat('x', 10)]], static fn(): ?string => null, false, Deadline::in(1), static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null));
        } catch (Oversized $error) {
            return [$alive, null, $error->getMessage()];
        }

        return [$alive, 'sent', null];
    });
    $written = substr(peerArrived($peer), 24);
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
    $peer->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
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
        $peer->write(H2::response(3, 200));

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
    $peer->write(H2::settings());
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
    $peer->write(H2::settings());

    expect(static fn() => Tasks::run(static function () use ($session): void {
        Scope::open(static function (Scope $scope) use ($session): void {
            $scope->spawn(static fn(): Throwable|array => sessionSend($session, 5));
            Task::sleep(0.02);
            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class);
    $written = substr((string) $peer->read(65_536, 0), 24);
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

/** @return list<array{int, ErrorCode|int}> */
function peerResets(NetConnection $peer): array
{
    $written = substr(peerArrived($peer), 24);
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
        $peer->write(H2::settings() . H2::headers(3, [[':status', '200'], ['content-length', '6']]) . H2::data(3, 'abc', false) . H2::data(3, 'def', true) . H2::response(5, 200, [], 'xyz'));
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
        $peer->write(H2::settings() . H2::headers(3, [[':status', '200'], ['content-length', '6']]) . H2::data(3, 'abc', false));
        $writing->wait();
        $reader->cancel();
        Task::sleep(0.05);
        $peer->write(H2::data(3, 'def', true));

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
        $peer->write(H2::settings() . H2::headers(1, [[':status', '200'], ['content-length', '6']]) . H2::data(1, 'abc', false));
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
        while ($bytes !== '' && count($results) < 2) {
            $bytes = substr($bytes, $peer->writeSome($bytes, 0.1));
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

/** @return list<array{FrameType, int, string}> */
function framesIn(string $written, bool $whole = true): array
{
    $offset = str_starts_with($written, Session::PREFACE) ? 24 : 0;
    $frames = [];

    while (($frame = new Frames()->decode($written, $offset, 16_777_215)) instanceof Frame) {
        $frames[] = [$frame->type, $frame->stream, $frame->payload];
    }

    return !$whole || $offset === strlen($written) ? $frames : throw new RuntimeException(sprintf('The bytes did not end on a frame: %d of %d read.', $offset, strlen($written)));
}

it('keeps the connection working after a request times out in its flush: once the server reads, the next request gets its response', function (): void {
    [$session, $connection, $peer] = socketSession(16_384);
    $peer->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    $written = '';
    [$first, $second] = Tasks::run(static function () use ($session, $peer, &$written): array {
        $sent = 0;
        $first = sessionSend($session, 0.1, static function () use (&$sent): ?string {
            return $sent++ < 16 ? str_repeat('w', 16_384) : null;
        }, 'POST');
        Tasks::spawn(static function () use ($peer, &$written): void {
            $until = hrtime(true) + 5_000_000_000;

            while (!in_array(3, headersIn($written), true) && hrtime(true) < $until) {
                $written .= (string) $peer->read(65_536, 1);
            }

            $peer->write(H2::response(3, 200));
        });

        return [$first, sessionSend($session, 2)];
    });
    $control = array_values(array_filter(array_map(static fn(array $frame): ?array => in_array($frame[0], [FrameType::Headers, FrameType::RstStream], true) ? [$frame[0], $frame[1]] : null, framesIn($written))));

    expect([$first instanceof Failure ? [$first->failure, $first->sent] : $first, $session->closed(), is_array($second) ? (string) $second[0] : $second, $connection->reusable])->toBe([[NetworkFailure::Timeout, true], false, '200', true])
        ->and($control)->toBe([[FrameType::Headers, 1], [FrameType::RstStream, 1], [FrameType::Headers, 3]]);
});

it('keeps a TLS connection on 16 KiB socket buffers working while requests time out in their flush to a slowly reading server: the uploads beside them and the next request get their responses', function (): void {
    if (!extension_loaded('sockets')) {
        $this->markTestSkipped('ext-sockets is not loaded, so the socket buffers cannot be made small');
    }

    $certificate = AsyncCertificates::issue(['localhost']);
    [$shorts, $longs, $last, $closed] = Tasks::run(static function () use ($certificate): array {
        [$client, , $far] = Scope::open(static fn(Scope $scope): array => AsyncTls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both, alpn: ['h2']), ['local_cert' => $certificate->both, 'alpn_protocols' => 'h2'], buffers: 16_384));
        $session = new Session(new Connection('https://localhost:443', $client, '2'));
        fwrite($far, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
        $fast = false;
        Tasks::spawn(static function () use ($far, &$fast): void {
            $written = '';
            $offset = 24;

            for (;;) {
                $bytes = (string) @fread($far, $fast ? 65_536 : 3_000);
                $written .= $bytes;

                while (strlen($written) >= 24 && ($frame = new Frames()->decode($written, $offset, 16_777_215)) instanceof Frame) {
                    if (in_array($frame->type, [FrameType::Data, FrameType::Headers], true) && $frame->has(Frame::END_STREAM)) {
                        fwrite($far, H2::response($frame->stream, 200));
                    }
                }

                $bytes === '' || !$fast ? Task::sleep(0.002) : Task::pass();
            }
        });
        $upload = static function (float $timeout, int $chunks) use ($session): Throwable|array {
            $sent = 0;

            return sessionSend($session, $timeout, static function () use (&$sent, $chunks): ?string {
                return $sent++ < $chunks ? str_repeat('w', 16_384) : null;
            }, 'POST');
        };
        $long = [Tasks::spawn(static fn(): Throwable|array => $upload(20, 64)), Tasks::spawn(static fn(): Throwable|array => $upload(20, 64))];
        $shorts = [];

        for ($round = 0; $round < 8; ++$round) {
            $short = $upload(0.05, 4_096);
            $shorts[] = $short instanceof Failure ? [$short->failure, $short->sent] : $short;
        }

        $fast = true;
        $longs = array_map(static fn(Task $task): mixed => ($result = $task->await()) instanceof Throwable ? $result::class . ': ' . $result->getMessage() : (string) $result[0], $long);
        $last = sessionSend($session, 5);

        return [$shorts, $longs, $last instanceof Throwable ? $last::class . ': ' . $last->getMessage() : (string) $last[0], $session->closed()];
    });

    expect($shorts)->toBe(array_fill(0, 8, [NetworkFailure::Timeout, true]))
        ->and($longs)->toBe(['200', '200'])
        ->and($last)->toBe('200')
        ->and($closed)->toBeFalse();
});

it('delivers every byte once and in order when a short flush is followed by a PING answer, a WINDOW_UPDATE and a new request', function (): void {
    [$session, , $peer] = socketSession(16_384);
    $peer->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    $body = str_repeat('d', 2_162_688);
    [$results, $written] = Tasks::run(static function () use ($session, $peer, $body): array {
        $results = [];
        Tasks::spawn(static function () use ($session, &$results): void {
            $results[1] = sessionStore($session, static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null), 5);
        });
        Task::sleep(0.01);
        $sent = 0;
        $results[3] = sessionSend($session, 0.1, static function () use (&$sent): ?string {
            return $sent++ < 16 ? str_repeat('w', 16_384) : null;
        }, 'POST');
        $peer->write(H2::ping('answer!!') . H2::headers(1, [[':status', '200']]));

        for ($offset = 0; $offset < strlen($body); $offset += 16_384) {
            $peer->write(H2::data(1, substr($body, $offset, 16_384), $offset + 16_384 >= strlen($body)));
        }

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        $reader = Tasks::spawn(static function () use ($peer): string {
            $written = '';
            $until = hrtime(true) + 5_000_000_000;

            while (!in_array(5, headersIn($written), true) && hrtime(true) < $until) {
                $written .= (string) $peer->read(65_536, 1);
            }

            $peer->write(H2::response(5, 200));

            return $written;
        });
        $results[5] = sessionSend($session, 2);

        return [$results, $reader->await()];
    });
    $frames = framesIn($written);
    $control = array_values(array_filter(array_map(static fn(array $frame): ?array => match ($frame[0]) {
        FrameType::Headers, FrameType::RstStream => [$frame[0], $frame[1]],
        FrameType::Ping => [$frame[0], $frame[2]],
        FrameType::WindowUpdate => $frame[1] === 1 ? [$frame[0], $frame[1]] : null,
        default => null,
    }, $frames)));
    $uploaded = implode('', array_map(static fn(array $frame): string => $frame[0] === FrameType::Data && $frame[1] === 3 ? $frame[2] : '', $frames));

    expect($control)->toBe([[FrameType::Headers, 1], [FrameType::Headers, 3], [FrameType::RstStream, 3], [FrameType::Ping, 'answer!!'], [FrameType::WindowUpdate, 1], [FrameType::Headers, 5]])
        ->and($uploaded)->toBe(str_repeat('w', strlen($uploaded)))
        ->and(strlen($uploaded) % 16_384)->toBe(0)
        ->and($results[1])->toBe([200, $body])
        ->and($results[3] instanceof Failure ? $results[3]->failure : $results[3])->toBe(NetworkFailure::Timeout)
        ->and(is_array($results[5]) ? $results[5][0] : $results[5])->toBe(200)
        ->and($session->closed())->toBeFalse();
});

/** @return array{NetConnection, NetConnection} */
function tcpPair(bool $tls): array
{
    $listener = Tcp::listen('127.0.0.1', 0);
    $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 5);
    $server = $listener->accept(timeout: 5) ?? throw new RuntimeException('The listener accepted nothing within 5 seconds.');
    $listener->close();

    if ($tls) {
        $certificate = AsyncCertificates::issue(['localhost']);
        Scope::open(static function (Scope $scope) use ($client, $server, $certificate): void {
            $scope->spawn(static fn() => $server->secure(new TlsServer(new Certificate($certificate->chain, $certificate->key)), timeout: 5));
            $client->secure(new TlsClient('localhost', caFile: $certificate->chain), timeout: 5);
        });
    }

    return [$client, $server];
}

/** @return array{counted: int, queued: int, outbox: int, flushing: bool, starts: array<int, int>, uncounted: int} */
function lineState(Session $session, Connection $connection): array
{
    $queued = new ReflectionProperty(Session::class, 'queued')->getValue($session);
    $outbox = new ReflectionProperty(Session::class, 'outbox')->getValue($session);
    $streams = new ReflectionProperty(Session::class, 'streams')->getValue($session);

    if (!is_int($queued) || !is_string($outbox) || !is_array($streams)) {
        throw new LogicException('Session keeps $queued, $outbox and $streams.');
    }

    return [
        'counted' => $queued - strlen($outbox),
        'queued' => $queued,
        'outbox' => strlen($outbox),
        'flushing' => new ReflectionProperty(Session::class, 'flushing')->getValue($session) === true,
        'starts' => array_map(static fn(mixed $stream): int => $stream instanceof Stream ? $stream->startsAt : -1, $streams),
        'uncounted' => $connection->uncounted,
    ];
}

/** @param Closure(): bool $holds */
function lineUntil(Closure $holds, Session $session, Connection $connection): void
{
    for ($turn = 0; $turn < 100_000 && !$holds(); ++$turn) {
        Task::pass();
    }

    if (!$holds()) {
        throw new RuntimeException('The session never reached the state the test waits for: ' . json_encode(lineState($session, $connection), JSON_THROW_ON_ERROR));
    }
}

/** @return array{sent: array<string, bool|string>, observer: string} */
function lineEnds(bool $secure, bool $reader, string $layout): array
{
    return Tasks::run(static function () use ($secure, $reader, $layout): array {
        [$near, $peer] = Loopbacks::pair(8_192, $secure);
        $connection = new Connection('https://example.test:443', $near, '2');
        $session = new Session($connection);
        $peer->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
        $state = static fn(): array => lineState($session, $connection);
        $until = static function (Closure $holds) use ($session, $connection): void {
            lineUntil($holds, $session, $connection);
        };
        $outcomes = [];
        $spawned = 0;
        $spawn = static function (string $name, Closure $send) use (&$outcomes, &$spawned, $state, $until): void {
            ++$spawned;
            $before = count($state()['starts']);
            Tasks::spawn(static function () use ($name, $send, &$outcomes): void {
                $outcomes[$name] = $send();
            });
            $until(static fn(): bool => count($state()['starts']) > $before || isset($outcomes[$name]));
        };

        if ($reader) {
            $spawn('reader', static fn(): Throwable|array => sessionLarge($session, 5, ''));
            $until(static fn(): bool => $state()['outbox'] === 0);
        }

        $chunks = 0;
        $spawn('counted', $layout === 'after a full count' ? static fn(): Throwable|array => sessionLarge($session, 5, str_repeat('~', 20_000)) : static fn(): Throwable|array => sessionSend($session, 5, static function () use (&$chunks): ?string {
            return $chunks++ < 64 ? str_repeat('w', 4_096) : null;
        }, 'POST'));
        $until(static fn(): bool => $state()['counted'] === 8_192 && $state()['flushing']);
        $left = $state()['outbox'];

        if ($left < 2) {
            throw new RuntimeException(sprintf('The write that filled the connection left %d bytes, and the layout needs at least 2.', $left));
        }

        if ($layout === 'beyond') {
            $spawn('inside', static fn(): Throwable|array => sessionLarge($session, 5, str_repeat('~', 20_000)));
            $spawn('beyond', static fn(): Throwable|array => sessionLarge($session, 5, ''));
            $peer->read(1, 0);
            $until(static fn(): bool => $state()['counted'] === 8_193 && $state()['flushing']);
            $spawn('late', static fn(): Throwable|array => sessionLarge($session, 5, ''));
        } elseif ($layout === 'late within') {
            $spawn('late', static fn(): Throwable|array => sessionLarge($session, 5, ''));

            if ($reader) {
                $queued = $state()['outbox'];
                $peer->write(H2::ping('pinging!'));
                $until(static fn(): bool => $state()['outbox'] === $queued + 17);
            }
        } else {
            $acknowledged = $state()['queued'] + ($reader ? 0 : 9);
            $owed = $acknowledged - 8_192;
            $until(static function () use ($peer, $state, $acknowledged, &$owed): bool {
                if ($owed > 0) {
                    $owed -= strlen($peer->read($owed, 0) ?? '');
                }

                return $owed === 0 && $state()['queued'] === $acknowledged && $state()['outbox'] === 0 && !$state()['flushing'];
            });

            if (!$reader) {
                $peer->write(H2::response(1, 200));
                $until(static function () use (&$outcomes): bool {
                    return isset($outcomes['counted']);
                });
            }

            $spawn('in flight', static fn(): Throwable|array => sessionLarge($session, 5, ''));
            $until(static fn(): bool => $state()['flushing']);
        }

        $peer->close();
        $until(static function () use (&$outcomes, &$spawned): bool {
            return count($outcomes) === $spawned;
        });
        $observer = '';

        foreach ($outcomes as $outcome) {
            if ($outcome instanceof Failure) {
                $observer = $outcome->getMessage();
            }
        }

        return [
            'sent' => array_map(static fn(Throwable|array $outcome): bool|string => $outcome instanceof Failure && $outcome->failure === NetworkFailure::Closed ? (bool) $outcome->sent : get_debug_type($outcome), $outcomes),
            'observer' => $observer,
        ];
    });
}

it('draws one line between sent and unsent when the session ends with frames queued, whether the waiting writer or a waiting reader notices the loss: the counted bytes, and on a secure connection the first 16 KiB a write was handed, are sent; bytes queued while a write waited never were', function (bool $secure, string $layout, array $expected): void {
    $writer = lineEnds($secure, false, $layout);
    $reader = lineEnds($secure, true, $layout);
    $shared = static fn(array $sent): array => array_intersect_key($sent, $expected);

    expect([$writer['observer'], $reader['observer']])->toBe(['the HTTP/2 connection broke while a frame was being sent', 'the server reset the connection before the response was complete'])
        ->and($shared($writer['sent']))->toBe($expected)
        ->and($shared($reader['sent']))->toBe($expected)
        ->and($reader['sent']['reader'])->toBeTrue();
})->with([
    'secure, a write in flight handed a stream inside its first 16 KiB and one beyond, then another stream queued' => [true, 'beyond', ['counted' => true, 'inside' => true, 'beyond' => false, 'late' => false]],
    'plain, a write in flight handed a stream inside its first 16 KiB and one beyond, then another stream queued' => [false, 'beyond', ['counted' => true, 'inside' => false, 'beyond' => false, 'late' => false]],
    'secure, a stream queued within 16 KiB of the count while a write waited' => [true, 'late within', ['counted' => true, 'late' => false]],
    'plain, a stream queued within 16 KiB of the count while a write waited' => [false, 'late within', ['counted' => true, 'late' => false]],
    'secure, a write in flight after one that counted all it was handed' => [true, 'after a full count', ['in flight' => true]],
    'plain, a write in flight after one that counted all it was handed' => [false, 'after a full count', ['in flight' => false]],
]);

it('reports every request Closed when a real connection ends with frames queued, a request whose HEADERS were counted as sent, and no request sent that starts after one that is not, on TLS and on plain TCP', function (bool $tls): void {
    [$outcomes, $closed] = Tasks::run(static function () use ($tls): array {
        [$client, $server] = tcpPair($tls);
        $connection = new Connection('https://localhost:443', $client, '2');
        $session = new Session($connection);
        $server->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
        $outcomes = [];
        $chunks = 0;
        $spawn = static function (int $index, Closure $send) use (&$outcomes): void {
            Tasks::spawn(static function () use ($index, $send, &$outcomes): void {
                $outcomes[$index] = $send();
            });
        };
        $wait = static function (Closure $holds) use ($session, $connection): void {
            $until = hrtime(true) + 5_000_000_000;

            while (!$holds()) {
                if (hrtime(true) > $until) {
                    throw new RuntimeException('The session never reached the state the test waits for: ' . json_encode(lineState($session, $connection), JSON_THROW_ON_ERROR));
                }

                Task::sleep(0.001);
            }
        };
        $spawn(0, static fn(): Throwable|array => sessionSend($session, 5, static function () use (&$chunks): ?string {
            return $chunks++ < 16_384 ? str_repeat('w', 4_096) : null;
        }, 'POST'));
        $wait(static fn(): bool => lineState($session, $connection)['counted'] > (lineState($session, $connection)['starts'][1] ?? PHP_INT_MAX) && lineState($session, $connection)['flushing']);
        $spawn(1, static fn(): Throwable|array => sessionLarge($session, 5, str_repeat('~', 20_000)));
        $spawn(2, static fn(): Throwable|array => sessionLarge($session, 5, ''));
        $wait(static fn(): bool => count(lineState($session, $connection)['starts']) === 3);
        $server->close();
        $wait(static function () use (&$outcomes): bool {
            return count($outcomes) === 3;
        });
        ksort($outcomes);

        return [$outcomes, $session->closed()];
    });
    $sent = array_map(static fn(Throwable|array $outcome): ?bool => $outcome instanceof Failure ? $outcome->sent : null, $outcomes);

    expect(array_map(static fn(Throwable|array $outcome): ?NetworkFailure => $outcome instanceof Failure ? $outcome->failure : null, $outcomes))->toBe([NetworkFailure::Closed, NetworkFailure::Closed, NetworkFailure::Closed])
        ->and($sent[0])->toBeTrue()
        ->and($sent)->toBe(array_values(array_merge(array_filter($sent), array_filter($sent, static fn(?bool $each): bool => $each !== true))))
        ->and($closed)->toBeTrue();
})->with(['TLS' => [true], 'TCP' => [false]]);

it('counts a request that times out while its connection stays open as sent once its frames are queued, behind a stalled connection on TLS and on plain TCP', function (bool $tls): void {
    $outcomes = Tasks::run(static function () use ($tls): array {
        [$client, $server] = tcpPair($tls);
        $session = new Session(new Connection('https://localhost:443', $client, '2'));
        $server->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
        $chunks = 0;
        $outcomes = [sessionSend($session, 0.3, static function () use (&$chunks): ?string {
            return $chunks++ < 16_384 ? str_repeat('w', 4_096) : null;
        }, 'POST')];
        $outcomes[] = sessionLarge($session, 0.05, str_repeat('~', 20_000));
        $outcomes[] = sessionLarge($session, 0.05, '');
        $outcomes[] = $session->closed();
        $server->close();

        return $outcomes;
    });
    $closed = array_pop($outcomes);

    expect(array_map(static fn(Throwable|array $outcome): array => $outcome instanceof Failure ? [$outcome->failure, $outcome->sent] : [get_debug_type($outcome), null], $outcomes))
        ->toBe([[NetworkFailure::Timeout, true], [NetworkFailure::Timeout, true], [NetworkFailure::Timeout, true]])
        ->and($closed)->toBeFalse();
})->with(['TLS' => [true], 'TCP' => [false]]);

function sessionLarge(Session $session, float $timeout, string $value): Throwable|array
{
    try {
        return $session->send([[':method', 'GET'], [':scheme', 'https'], [':authority', 'localhost'], [':path', '/'], ...($value === '' ? [] : [['x-large', $value]])], static fn(): ?string => null, false, Deadline::in($timeout), static fn(): BodySink => BodySink::open(new HttpFactory(), null, null, null));
    } catch (Throwable $error) {
        return $error;
    }
}

it('sends each byte once when a second request flushes while the first waits for a full connection to drain', function (): void {
    [$session, , $peer] = socketSession(16_384);
    $peer->write(H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    [$results, $written] = Tasks::run(static function () use ($session, $peer): array {
        $results = [];
        Tasks::spawn(static function () use ($session, &$results): void {
            $sent = 0;
            $results[1] = sessionSend($session, 5, static function () use (&$sent): ?string {
                return $sent++ < 8 ? str_repeat('w', 16_384) : null;
            }, 'POST');
        });
        Tasks::spawn(static function () use ($session, &$results): void {
            Task::sleep(0.02);
            $results[3] = sessionSend($session, 5);
        });
        Task::sleep(0.05);
        $written = '';
        $until = hrtime(true) + 5_000_000_000;

        while ((count(array_filter(framesIn($written, false), static fn(array $frame): bool => $frame[0] === FrameType::Data && $frame[1] === 1)) < 8 || !in_array(3, headersIn($written), true)) && hrtime(true) < $until) {
            $written .= (string) $peer->read(65_536, 1);
        }

        $peer->write(H2::response(1, 200) . H2::response(3, 200));

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        return [$results, $written];
    });
    $uploaded = implode('', array_map(static fn(array $frame): string => $frame[0] === FrameType::Data && $frame[1] === 1 ? $frame[2] : '', framesIn($written)));

    expect([is_array($results[1]) ? $results[1][0] : $results[1], is_array($results[3]) ? $results[3][0] : $results[3], $uploaded])->toBe([200, 200, str_repeat('w', 131_072)])
        ->and(headersIn($written))->toBe([1, 3]);
});

it('fails a request waiting for its response with a long deadline as soon as another request finds the write side lost, with the error broken() gave it and its HEADERS counted as sent', function (): void {
    [$near, $peer] = Loopback::pair();
    $session = new Session(new Connection('http://example.test:80', $near, '2'));
    $peer->write(H2::settings());
    $outcomes = Tasks::run(static function () use ($session, $peer, $near): array {
        return Scope::open(static function () use ($session, $peer, $near): array {
            $outcomes = [];
            Tasks::spawn(static function () use ($session, &$outcomes): void {
                $outcomes['waiting'] = sessionSend($session, 60);
            });
            $arrived = '';

            while (!str_contains($arrived, "\x01\x05\x00\x00\x00\x01")) {
                $arrived .= $peer->read(timeout: 1) ?? '';
            }

            $socket = new ReflectionProperty(NetConnection::class, 'socket')->getValue($near);

            if (!$socket instanceof Socket) {
                throw new LogicException('A Loopback connection holds its socket in $socket.');
            }

            $socket->gone = true;
            $outcomes['writing'] = sessionSend($session, 60, static fn(): ?string => null, 'POST');

            while (!isset($outcomes['waiting'])) {
                Task::sleep(0.001);
            }

            return $outcomes;
        }, timeout: 5);
    });

    expect(array_map(static fn(Throwable|array $outcome): array => $outcome instanceof Failure ? [$outcome->failure, $outcome->getMessage(), $outcome->sent] : [get_debug_type($outcome)], $outcomes))->toBe([
        'writing' => [NetworkFailure::Closed, 'the HTTP/2 connection broke while a frame was being sent', false],
        'waiting' => [NetworkFailure::Closed, 'the HTTP/2 connection broke while a frame was being sent', true],
    ])->and($session->closed())->toBeTrue();
});
