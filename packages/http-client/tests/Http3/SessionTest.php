<?php

declare(strict_types=1);

use Psr\Http\Message\StreamInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Decoder as BodyDecoder;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\FrameType;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
use PsrComponents\Http\Client\Internal\Http3\Session;
use PsrComponents\Http\Client\Internal\Io\Budget;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Fixtures\BlockingStream;
use PsrComponents\Http\Client\Tests\Fixtures\FailingStreams;
use PsrComponents\Http\Client\Tests\Fixtures\WaitingStream;
use PsrComponents\Http\Client\Tests\Support\Http3\H3;
use PsrComponents\Http\Client\Tests\Support\Http3\H3App;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Session;
use PsrComponents\Http\Client\Tests\Support\Http3\ScriptedQuic;
use PsrComponents\Http\Client\Tests\Support\Http3\SpyQuic;
use PsrComponents\Http\Client\Tests\Support\Quic\DroppingDatagrams;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Factory\HttpFactory;
use Random\Engine\Mt19937;
use Random\Randomizer;

afterEach(fn() => H3Server::stopAll());

it('sends a GET and returns the status, the fields and the body', function (): void {
    $server = H3Server::start([H3Reply::response(200, ['x-answer' => 'yes'], 'answer')]);
    $get = H3::get($server, '/question');
    $result = Tasks::run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), $get));

    expect($result)->toBe([200, [['x-answer', 'yes']], 'answer'])
        ->and($server->requests())->toBe([['stream' => 0, 'fields' => [[':method', 'GET'], [':scheme', 'https'], [':authority', '127.0.0.1:' . $server->port()], [':path', '/question']], 'body' => '', 'ended' => true]]);
});

it('uploads a body of 1 MiB and reads it back byte for byte', function (): void {
    $server = H3Server::start([H3Reply::echo()]);
    $post = H3Session::post($server);
    $body = new Randomizer(new Mt19937(6))->getBytes(1 << 20);
    $result = Tasks::run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), $post, $body));
    $requests = $server->requests();

    expect(is_array($result) ? [$result[0], md5($result[2])] : $result)->toBe([200, md5($body)])
        ->and(md5($requests[0]['body']))->toBe(md5($body))
        ->and($requests[0]['ended'])->toBeTrue();
});

it('returns a response without a body, after an interim response, or with trailers', function (H3Reply $reply, bool $head, array $expected): void {
    $server = H3Server::start([$reply]);
    $fields = $head ? H3Session::head($server) : H3::get($server);
    $result = Tasks::run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), $fields, head: $head));

    expect($result)->toBe($expected);
})->with([
    'HEAD' => [fn(): H3Reply => H3Reply::response(200, ['content-length' => '5']), true, [200, [['content-length', '5']], '']],
    '204' => [fn(): H3Reply => H3Reply::response(204), false, [204, [], '']],
    '103 then 200' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '103'], ['link', '</style.css>; rel=preload']]) . H3::headers([[':status', '200']]) . H3::data('final')), false, [200, [], 'final']],
    'trailers' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '4']]) . H3::data('body') . H3::headers([['x-checksum', 'abc']])), false, [200, [['content-length', '4']], 'body']],
    'a body in pieces' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200']]) . H3::data('one ') . H3::data('two')), false, [200, [], 'one two']],
    'zero-length DATA frames around the body' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '4']]) . H3::data('') . H3::data('body') . H3::data('') . H3::headers([['x-checksum', 'abc']])), false, [200, [['content-length', '4']], 'body']],
    'a zero-length DATA frame in a 204' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '204']]) . H3::data('')), false, [204, [], '']],
    'a zero-length DATA frame in the response to HEAD' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '5']]) . H3::data('')), true, [200, [['content-length', '5']], '']],
]);

it('completes ten concurrent requests from ten fibers on one session', function (): void {
    $server = H3Server::start(array_map(static fn(int $n): H3Reply => H3Reply::response(200, [], 'reply ' . $n), range(0, 9)));
    $get = H3::get($server);
    [$results, $streams] = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));
        $results = H3Session::concurrently(array_fill(0, 10, static fn(): array|Throwable => H3Session::send($session, $get)));

        return [$results, $session->streams()];
    });
    $bodies = array_map(static fn(mixed $result): mixed => is_array($result) ? $result[2] : $result, $results);
    sort($bodies);
    $seen = array_column($server->requests(), 'stream');
    sort($seen);

    expect($bodies)->toBe(array_map(static fn(int $n): string => 'reply ' . $n, range(0, 9)))
        ->and($seen)->toBe(range(0, 36, 4))
        ->and($streams)->toBe(0);
});

it('waits for stream credit and reports each grant through onLimit', function (): void {
    $server = H3Server::start(array_fill(0, 5, H3Reply::response(200, [], 'ok')), 2);
    $get = H3::get($server);
    [$results, $grants, $before, $after] = Tasks::run(static function () use ($server, $get): array {
        $grants = [];
        $session = null;
        $session = new Session(H3::connect($server), onLimit: static function () use (&$grants, &$session): void {
            $current = $session ?? throw new LogicException('onLimit fired before the session existed.');
            $grants[] = [$current->limit(), $current->streams()];
        });
        $before = [$session->streams(), $session->limit()];
        $results = H3Session::concurrently(array_fill(0, 5, static fn(): array|Throwable => H3Session::send($session, $get)));
        $granted = $grants;
        H3Session::eventually(static function () use ($session): int {
            Task::sleep(0.01);
            $session->alive();

            return $session->limit();
        }, static fn(int $limit): bool => $limit === 2);

        return [$results, $granted, $before, [$session->streams(), $session->limit()]];
    });

    expect($results)->toBe(array_fill(0, 5, [200, [], 'ok']))
        ->and(\count($grants))->toBeGreaterThanOrEqual(2)
        ->and(array_filter($grants, static fn(array $grant): bool => $grant[0] - $grant[1] < 1 || $grant[0] - $grant[1] > 2))->toBe([])
        ->and($before)->toBe([0, 2])
        ->and($after)->toBe([0, 2]);
});

it('resets its sending side with H3_NO_ERROR when the response completes during the upload, so the stream credit returns', function (): void {
    $server = H3Server::start([...array_fill(0, 5, H3Reply::response(401)->early()), H3Reply::response(200, [], 'next')], 2);
    $post = H3Session::post($server);
    $body = str_repeat('x', 1 << 20);
    [$results, $next] = Tasks::run(static function () use ($server, $post, $body): array {
        $session = new Session(H3::connect($server));
        $results = array_map(static fn(int $n): array|Throwable => H3Session::send($session, $post, $body, timeout: 2), range(1, 5));

        return [$results, H3Session::send($session, H3::get($server))];
    });
    $resets = H3Session::eventually(
        static fn(): array => array_values(array_filter($server->events(), static fn(array $event): bool => $event[0] === 'RESET_STREAM')),
        static fn(array $resets): bool => \count($resets) >= 5,
    );

    expect($results)->toBe(array_fill(0, 5, [401, [], '']))
        ->and($next)->toBe([200, [], 'next'])
        ->and($resets)->toBe(array_map(static fn(int $id): array => ['RESET_STREAM', $id, 0x100], range(0, 16, 4)))
        ->and(array_map(static fn(array $request): int => \strlen($request['body']), $server->requests()))->each->toBeLessThan(1 << 20);
});

it('resets its sending side with H3_REQUEST_CANCELLED when the server resets the stream during the upload', function (): void {
    $server = H3Server::start([H3Reply::reset(0x102)->early(), H3Reply::response(200, [], 'next')], 1);
    $results = Tasks::run(static function () use ($server): array {
        $session = new Session(H3::connect($server));

        return [H3Session::send($session, H3Session::post($server), str_repeat('x', 1 << 20), timeout: 2), H3Session::send($session, H3::get($server), timeout: 2)];
    });

    expect($results[0] instanceof Failure ? $results[0]->failure : $results[0])->toBe(NetworkFailure::Closed)
        ->and($results[1])->toBe([200, [], 'next'])
        ->and(H3Session::eventually($server->events(...), static fn(array $events): bool => $events !== []))->toBe([['RESET_STREAM', 0, 0x10c]]);
});

it('reports a session whose connection fails while idle as dead without throwing', function (): void {
    $server = H3Server::start([H3Reply::response(200)]);
    [$result, $alive, $closed] = Tasks::run(static function () use ($server): array {
        $quic = new SpyQuic(H3::connect($server));
        $session = new Session($quic);
        $result = H3Session::send($session, H3::get($server));
        $quic->processFailure = new Failure(NetworkFailure::Timeout, 'the socket stalled');

        return [$result, $session->alive(), $session->closed()];
    });

    expect($result)->toBe([200, [], ''])
        ->and($alive)->toBeFalse()
        ->and($closed)->toBeTrue();
});

it('sends exactly SETTINGS {0x06: 65536} on its control stream, retrying until a unidirectional stream is granted', function (int $refused): void {
    $server = H3Server::start([H3Reply::response(200)]);
    $get = H3::get($server);
    [$result, $calls] = Tasks::run(static function () use ($server, $get, $refused): array {
        $quic = new SpyQuic(H3::connect($server), $refused);
        $result = H3Session::send(new Session($quic), $get);

        return [$result, $quic->unidirectionalCalls];
    });

    expect($result)->toBe([200, [], ''])
        ->and($calls)->toBe($refused + 1)
        ->and(H3Session::eventually($server->settings(...), static fn(array $settings): bool => $settings !== []))->toBe([0x06 => 65_536]);
})->with([0, 2]);

it('skips a reserved frame type between HEADERS and DATA', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200']]) . Frames::encode(0x21, 'grease') . H3::data('body'))]);
    $result = Tasks::run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), H3::get($server)));

    expect($result)->toBe([200, [], 'body']);
});

it('ignores a reserved setting and accepts a SETTINGS frame of exactly 4,096 bytes', function (string $control): void {
    $server = H3Server::start([H3Reply::response(200, [], 'ok')], control: $control);
    $result = Tasks::run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), H3::get($server)));

    expect($result)->toBe([200, [], 'ok']);
})->with([
    'a reserved setting' => [fn(): string => Frames::settings([0x06 => 65_536, 0x21 => 7])],
    '4,096 bytes' => [fn(): string => H3Session::settingsOfSize(4_096)],
]);

it('stops a unidirectional stream of an unknown type with H3_STREAM_CREATION_ERROR and keeps the connection', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'one')->uni(0x21, 'extra'), H3Reply::response(200, [], 'two')]);
    $get = H3::get($server);
    $results = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));

        return [H3Session::send($session, $get), H3Session::send($session, $get)];
    });

    expect($results)->toBe([[200, [], 'one'], [200, [], 'two']])
        ->and(H3Session::settled($server->events(...), static fn(array $events): bool => $events !== []))->toBe([['STOP_SENDING', 7, 0x103]]);
});

it('reads the type of a unidirectional stream that arrives split across reads', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'one')->uniInPieces("\x40", "\x5f", 100_000), H3Reply::response(200, [], 'two')->delayed(300_000)]);
    $get = H3::get($server);
    $results = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));

        return [H3Session::send($session, $get), H3Session::send($session, $get)];
    });

    expect($results)->toBe([[200, [], 'one'], [200, [], 'two']])
        ->and(H3Session::settled($server->events(...), static fn(array $events): bool => $events !== []))->toBe([['STOP_SENDING', 7, 0x103]]);
});

it('reads QPACK encoder and decoder streams that touch no dynamic table and stays alive', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'ok')->uni(0x02, "\x20")->uni(0x03, "\x40")]);
    [$result, $alive, $draining] = Tasks::run(static function () use ($server): array {
        $session = new Session(H3::connect($server));
        $result = H3Session::send($session, H3::get($server));

        return [$result, $session->alive(), $session->draining()];
    });

    expect($result)->toBe([200, [], 'ok'])
        ->and($alive)->toBeTrue()
        ->and($draining)->toBeFalse();
});

it('closes the connection when the server breaks HTTP/3 on a request stream', function (H3Reply $reply, ErrorCode $code): void {
    $server = H3Server::start([$reply]);
    $get = H3::get($server);
    [$error, $closes, $closed, $again, $limit] = Tasks::run(static function () use ($server, $get): array {
        $quic = new SpyQuic(H3::connect($server));
        $session = new Session($quic);
        $error = H3Session::send($session, $get);

        return [$error, $quic->closes, $session->closed(), H3Session::send($session, $get), $session->limit()];
    });

    expect($error)->toBeInstanceOf(ProtocolError::class)
        ->and($error instanceof ProtocolError ? $error->error : null)->toBe($code)
        ->and($error->getMessage())->toStartWith('the server broke HTTP/3: ')->toEndWith(', so this client closed the connection with ' . ErrorCode::describe($code->value))->not->toContain('((')
        ->and(array_column($closes, 0))->toBe([$code->value])
        ->and($closed)->toBeTrue()
        ->and($again instanceof Failure ? [$again->failure, $again->sent] : $again)->toBe([NetworkFailure::Closed, false])
        ->and($limit)->toBe(0);
})->with([
    'DATA before HEADERS' => [fn(): H3Reply => H3Reply::raw(H3::data('early') . H3::headers([[':status', '200']])), ErrorCode::FrameUnexpected],
    'a zero-length DATA frame before HEADERS' => [fn(): H3Reply => H3Reply::raw(H3::data('') . H3::headers([[':status', '200']]) . H3::data('hello')), ErrorCode::FrameUnexpected],
    'a zero-length DATA frame after the trailers' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200']]) . H3::data('a') . H3::headers([['x-trailer', '1']]) . H3::data('')), ErrorCode::FrameUnexpected],
    'PUSH_PROMISE' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200']]) . Frames::encode(FrameType::PUSH_PROMISE, "\x00\x00\x00"), false), ErrorCode::IdError],
    'SETTINGS' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200']]) . Frames::settings([]), false), ErrorCode::FrameUnexpected],
    'GOAWAY' => [fn(): H3Reply => H3Reply::raw(H3Session::goaway(0), false), ErrorCode::FrameUnexpected],
    'a frame after the trailers' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200']]) . H3::headers([['x-trailer', '1']]) . H3::data('late')), ErrorCode::FrameUnexpected],
    'an HTTP/2 frame type' => [fn(): H3Reply => H3Reply::raw(Frames::encode(0x06, str_repeat("\x00", 8)), false), ErrorCode::FrameUnexpected],
    'a HEADERS frame of 65,537 bytes' => [fn(): H3Reply => H3Reply::raw(H3::headers(H3Session::sectionOfSize(65_537)), false), ErrorCode::ExcessiveLoad],
    'a dynamic table reference' => [fn(): H3Reply => H3Reply::raw(Frames::encode(FrameType::HEADERS, "\x01\x00\x80"), false), ErrorCode::QpackDecompressionFailed],
]);

it('fails a malformed response with Malformed and H3_MESSAGE_ERROR, and serves the next request on the connection', function (H3Reply $reply, bool $head, bool $open): void {
    $server = H3Server::start([$reply, H3Reply::response(200, [], 'next')]);
    $first = $head ? H3Session::head($server) : H3::get($server);
    [$failed, $next, $closed] = Tasks::run(static function () use ($server, $first, $head): array {
        $session = new Session(H3::connect($server));
        $failed = H3Session::send($session, $first, head: $head);

        return [$failed, H3Session::send($session, H3::get($server)), $session->closed()];
    });

    expect($failed)->toBeInstanceOf(Malformed::class)
        ->and($next)->toBe([200, [], 'next'])
        ->and($closed)->toBeFalse();

    if ($open) {
        expect(H3Session::settled($server->events(...), static fn(array $events): bool => $events !== []))->toBe([['STOP_SENDING', 0, 0x10e]]);
    }
})->with([
    'a body longer than its Content-Length' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '3']]) . H3::data('too long'), false), false, true],
    'a body shorter than its Content-Length' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '10']]) . H3::data('short')), false, false],
    'DATA on a 204' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '204']]) . H3::data('x'), false), false, true],
    'DATA on a 304' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '304']]) . H3::data('x'), false), false, true],
    'DATA on a HEAD response' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200']]) . H3::data('x'), false), true, true],
    'a field section of 65,537 bytes' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200'], ['x-big', str_repeat('a', 65_458)]]), false), false, true],
    'a field section of 201 lines' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200'], ...array_map(static fn(int $n): array => ['x-h' . $n, 'v'], range(1, 200))]), false), false, true],
    'a HEADERS frame of exactly 65,536 bytes' => [fn(): H3Reply => H3Reply::raw(H3::headers(H3Session::sectionOfSize(65_536)), false), false, true],
    'an upper-case field name' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200'], ['X-Upper', '1']]), false), false, true],
    'a 101 status' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '101']]), false), false, true],
    'trailers with a pseudo-header' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200']]) . H3::data('x') . H3::headers([[':status', '200']]), false), false, true],
    'FIN before the final HEADERS' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '103']])), false, false],
    'FIN in the middle of a frame' => [fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '200']]) . "\x00\x05abc"), false, false],
]);

it('sends only STOP_SENDING, not RESET_STREAM, for a malformed response that arrives after the server acknowledged the whole request', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '204']]) . H3::data('x'), false)->delayed(200_000), H3Reply::response(200, [], 'next')]);
    $get = H3::get($server);
    [$failed, $next] = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));

        return [H3Session::send($session, $get), H3Session::send($session, H3::get($server))];
    });

    expect($failed)->toBeInstanceOf(Malformed::class)
        ->and($next)->toBe([200, [], 'next'])
        ->and(H3Session::settled($server->events(...), static fn(array $events): bool => $events !== []))->toBe([['STOP_SENDING', 0, 0x10e]]);
});

it('advertises and enforces the field section limits of the decoder it is given', function (): void {
    $server = H3Server::start([H3Reply::response(200, ['x-big' => str_repeat('a', 1_000)])]);
    $get = H3::get($server);
    $result = Tasks::run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server), decoder: new Decoder(maxSize: 1_000, maxLines: 10)), $get));

    expect($result)->toBeInstanceOf(Malformed::class)
        ->and($result instanceof Throwable ? $result->getMessage() : null)->toBe('the response field section is larger than 1000 bytes or 10 lines')
        ->and(H3Session::eventually($server->settings(...), static fn(array $settings): bool => $settings !== []))->toBe([0x06 => 1_000]);
});

it('accepts a field section of exactly 65,536 bytes and of exactly 200 lines', function (array $headers): void {
    $server = H3Server::start([H3Reply::response(200, $headers)]);
    $result = Tasks::run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), H3::get($server)));

    expect($result)->toBe([200, array_map(null, array_keys($headers), array_values($headers)), '']);
})->with([
    '65,536 bytes' => [fn(): array => ['x-big' => str_repeat('a', 65_457)]],
    '200 lines' => [fn(): array => array_combine(array_map(static fn(int $n): string => 'x-h' . $n, range(1, 199)), array_fill(0, 199, 'v'))],
]);

it('cancels a response its sink refuses with H3_REQUEST_CANCELLED and serves the next request', function (Closure $sinkFor): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200']]) . H3::data('too long'), false), H3Reply::response(200, [], 'next')]);
    $get = H3::get($server);
    [$failed, $next] = Tasks::run(static function () use ($server, $get, $sinkFor): array {
        $session = new Session(H3::connect($server));

        return [H3Session::send($session, $get, sinkFor: $sinkFor), H3Session::send($session, $get)];
    });

    expect($failed)->toBeInstanceOf(Malformed::class)
        ->and($next)->toBe([200, [], 'next'])
        ->and(H3Session::settled($server->events(...), static fn(array $events): bool => $events !== []))->toBe([['STOP_SENDING', 0, 0x10c]]);
})->with([
    'the sink cannot open' => [static fn(): BodySink => throw new Malformed('the sink refused')],
    'the body is over the limit' => [H3Session::sink(3)],
]);

it('times out waiting requests, cancels their streams with H3_REQUEST_CANCELLED and keeps the connection', function (): void {
    $server = H3Server::start([H3Reply::silent(), H3Reply::silent()]);
    $get = H3::get($server);
    [$results, $closed] = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));
        $results = H3Session::concurrently([
            static fn(): array|Throwable => H3Session::send($session, $get, timeout: 1.5),
            static fn(): array|Throwable => H3Session::send($session, $get, timeout: 0.3),
        ]);

        return [$results, $session->closed()];
    });

    expect(array_map(static fn(mixed $result): mixed => $result instanceof Failure ? $result->failure : $result, $results))->toBe([NetworkFailure::Timeout, NetworkFailure::Timeout])
        ->and($results[1] instanceof Failure ? $results[1]->getMessage() : null)->toBe('the timeout passed')
        ->and(array_map(static fn(mixed $result): mixed => $result instanceof Throwable && $result->getPrevious() instanceof Failure ? $result->getPrevious()->failure : null, $results))->toBe([NetworkFailure::Timeout, NetworkFailure::Timeout])
        ->and($closed)->toBeFalse()
        ->and(H3Session::settled($server->events(...), static fn(array $events): bool => \count($events) >= 2))->toEqualCanonicalizing([['STOP_SENDING', 0, 0x10c], ['STOP_SENDING', 4, 0x10c]]);
});

it('times out a request still waiting for stream credit without touching any stream', function (): void {
    $server = H3Server::start([H3Reply::silent()], 1);
    $get = H3::get($server);
    [$results, $closed] = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));
        $results = H3Session::concurrently([
            static fn(): array|Throwable => H3Session::send($session, $get, timeout: 0.8),
            static fn(): array|Throwable => H3Session::send($session, $get, timeout: 0.2),
        ]);

        return [$results, $session->closed()];
    });

    expect(array_map(static fn(mixed $result): mixed => $result instanceof Failure ? $result->failure : $result, $results))->toBe([NetworkFailure::Timeout, NetworkFailure::Timeout])
        ->and($closed)->toBeFalse()
        ->and(array_column($server->requests(), 'stream'))->toBe([0]);
});

it('fails a request whose stream the server resets as Closed and serves the next', function (): void {
    $server = H3Server::start([H3Reply::reset(0x102), H3Reply::response(200, [], 'next')]);
    $get = H3::get($server);
    [$failed, $next] = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));

        return [H3Session::send($session, $get), H3Session::send($session, $get)];
    });

    expect($failed instanceof Failure ? [$failed->failure, $failed->sent, $failed->getMessage()] : $failed)->toBe([NetworkFailure::Closed, true, 'the server reset the request stream with H3_INTERNAL_ERROR (0x102). Retry the request; if it keeps happening, report it to the server operator.'])
        ->and($next)->toBe([200, [], 'next']);
});

it('fails open requests and closes the session when the server closes the connection', function (): void {
    $server = H3Server::start([H3Reply::silent()->thenClose(0x101)]);
    [$failed, $closed, $alive, $limit] = Tasks::run(static function () use ($server): array {
        $session = new Session(H3::connect($server));
        $failed = H3Session::send($session, H3::get($server));

        return [$failed, $session->closed(), $session->alive(), $session->limit()];
    });

    expect($failed instanceof Failure ? [$failed->failure, $failed->sent, $failed->stale] : $failed)->toBe([NetworkFailure::Closed, true, true])
        ->and($closed)->toBeTrue()
        ->and($alive)->toBeFalse()
        ->and($limit)->toBe(0);
});

it('closes the connection when the server breaks the rules of its control and QPACK streams', function (H3Reply $reply, ?string $control, ErrorCode $code): void {
    $server = H3Server::start([$reply], control: $control);
    $get = H3::get($server);
    [$error, $closes, $closed, $alive] = Tasks::run(static function () use ($server, $get): array {
        $quic = new SpyQuic(H3::connect($server));
        $session = new Session($quic);
        $error = H3Session::send($session, $get);

        return [$error, $quic->closes, $session->closed(), $session->alive()];
    });

    expect($error instanceof ProtocolError ? $error->error : $error)->toBe($code)
        ->and($error->getMessage())->toStartWith('the server broke HTTP/3: ')->toEndWith(', so this client closed the connection with ' . ErrorCode::describe($code->value))->not->toContain('((')
        ->and(array_column($closes, 0))->toBe([$code->value])
        ->and($closed)->toBeTrue()
        ->and($alive)->toBeFalse();
})->with([
    'no SETTINGS first' => [fn(): H3Reply => H3Reply::silent(), fn(): string => H3Session::goaway(0), ErrorCode::MissingSettings],
    'a reserved frame before SETTINGS' => [fn(): H3Reply => H3Reply::silent(), fn(): string => Frames::encode(0x21, 'x') . Frames::settings(H3App::SETTINGS), ErrorCode::MissingSettings],
    'an unknown frame before SETTINGS' => [fn(): H3Reply => H3Reply::silent(), fn(): string => Frames::encode(0x40, '') . Frames::settings(H3App::SETTINGS), ErrorCode::MissingSettings],
    'an empty DATA frame before SETTINGS' => [fn(): H3Reply => H3Reply::silent(), fn(): string => H3::data('') . Frames::settings(H3App::SETTINGS), ErrorCode::MissingSettings],
    'an HTTP/2 frame before SETTINGS' => [fn(): H3Reply => H3Reply::silent(), fn(): string => Frames::encode(0x06, str_repeat('p', 8)) . Frames::settings(H3App::SETTINGS), ErrorCode::MissingSettings],
    'a second SETTINGS' => [fn(): H3Reply => H3Reply::silent()->control(Frames::settings([])), null, ErrorCode::FrameUnexpected],
    'a second control stream' => [fn(): H3Reply => H3Reply::silent()->uni(0x00, Frames::settings([])), null, ErrorCode::StreamCreationError],
    'a push stream' => [fn(): H3Reply => H3Reply::silent()->uni(0x01, "\x00"), null, ErrorCode::IdError],
    'MAX_PUSH_ID' => [fn(): H3Reply => H3Reply::silent()->control(Frames::encode(FrameType::MAX_PUSH_ID, VarInt::encode(0))), null, ErrorCode::FrameUnexpected],
    'CANCEL_PUSH' => [fn(): H3Reply => H3Reply::silent()->control(Frames::encode(FrameType::CANCEL_PUSH, VarInt::encode(0))), null, ErrorCode::IdError],
    'DATA' => [fn(): H3Reply => H3Reply::silent()->control(H3::data('x')), null, ErrorCode::FrameUnexpected],
    'a zero-length DATA frame' => [fn(): H3Reply => H3Reply::silent()->control(H3::data('')), null, ErrorCode::FrameUnexpected],
    'a GOAWAY ID of 3' => [fn(): H3Reply => H3Reply::silent()->control(H3Session::goaway(3)), null, ErrorCode::IdError],
    'a GOAWAY ID above the previous one' => [fn(): H3Reply => H3Reply::silent()->control(H3Session::goaway(4) . H3Session::goaway(8)), null, ErrorCode::IdError],
    'an HTTP/2 setting' => [fn(): H3Reply => H3Reply::silent(), fn(): string => Frames::settings([0x02 => 1]), ErrorCode::SettingsError],
    'a control frame of 4,097 bytes' => [fn(): H3Reply => H3Reply::silent(), fn(): string => H3Session::settingsOfSize(4_097), ErrorCode::ExcessiveLoad],
    'the control stream ending' => [fn(): H3Reply => H3Reply::silent()->endControl(), null, ErrorCode::ClosedCriticalStream],
    'a STOP_SENDING on our control stream' => [fn(): H3Reply => H3Reply::silent()->stopControl(0x100), null, ErrorCode::ClosedCriticalStream],
    'a second QPACK encoder stream' => [fn(): H3Reply => H3Reply::silent()->uni(0x02, '')->uni(0x02, ''), null, ErrorCode::StreamCreationError],
    'the QPACK decoder stream ending' => [fn(): H3Reply => H3Reply::silent()->uni(0x03, '', true), null, ErrorCode::ClosedCriticalStream],
    'an encoder-stream insert' => [fn(): H3Reply => H3Reply::silent()->uni(0x02, "\xc0\x00"), null, ErrorCode::QpackEncoderStreamError],
    'a decoder-stream acknowledgement' => [fn(): H3Reply => H3Reply::silent()->uni(0x03, "\x80"), null, ErrorCode::QpackDecoderStreamError],
]);

it('reads the type of the first control frame when it arrives split across reads', function (H3Reply $second, array|ErrorCode $expected): void {
    $server = H3Server::start([H3Reply::response(200)->control("\x40"), $second], control: '');
    $get = H3::get($server);
    [$first, $result, $closes] = Tasks::run(static function () use ($get, $server): array {
        $quic = new SpyQuic(H3::connect($server));
        $session = new Session($quic);
        $first = H3Session::send($session, $get);

        return [$first, H3Session::send($session, $get), $quic->closes];
    });

    expect($first)->toBe([200, [], ''])
        ->and($result instanceof ProtocolError ? $result->error : $result)->toBe($expected)
        ->and(array_column($closes, 0))->toBe($expected instanceof ErrorCode ? [$expected->value] : []);
})->with([
    'SETTINGS' => [fn(): H3Reply => H3Reply::response(200)->control(Frames::settings(H3App::SETTINGS)), [200, [], '']],
    'a reserved frame' => [fn(): H3Reply => H3Reply::silent()->control("\x21\x00" . Frames::settings(H3App::SETTINGS)), ErrorCode::MissingSettings],
]);

it('reports a closed connection as Closed even after a GOAWAY', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'ok')->control(H3Session::goaway(4))->thenClose(0x100, 100_000)]);
    $get = H3::get($server);
    [$first, $second] = Tasks::run(static function () use ($get, $server): array {
        $session = new Session(H3::connect($server));
        $first = H3Session::send($session, $get);
        $draining = $session->draining();
        UdpServer::eventually(static fn(): bool => !$session->alive() && $session->closed());

        return [[$first, $draining], H3Session::send($session, $get)];
    });

    expect($first)->toBe([[200, [], 'ok'], true])
        ->and($second instanceof Failure ? [$second->failure, $second->sent, $second->stale, $second->getMessage()] : $second)->toBe([NetworkFailure::Closed, false, true, 'the HTTP/3 connection closed before the request was sent']);
});

it('reports a session that saw a GOAWAY as draining', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'ok')->control(H3Session::goaway(4))]);
    [$result, $draining, $alive] = Tasks::run(static function () use ($server): array {
        $session = new Session(H3::connect($server));
        $result = H3Session::send($session, H3::get($server));

        return [$result, $session->draining(), $session->alive()];
    });

    expect($result)->toBe([200, [], 'ok'])
        ->and($draining)->toBeTrue()
        ->and($alive)->toBeFalse();
});

it('keeps the connection alive past the QUIC idle timeout while a response is outstanding', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'slow')->delayed(1_500_000), H3Reply::response(200, [], 'next')], idleTimeoutMs: 600);
    $get = H3::get($server);
    $results = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));

        return [H3Session::send($session, $get), H3Session::send($session, $get)];
    });

    expect($results)->toBe([[200, [], 'slow'], [200, [], 'next']])
        ->and($server->connections())->toBe(1);
});

it('lets the QUIC idle timeout close a connection with no request outstanding, however often it is checked', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'ok')], idleTimeoutMs: 300);
    [$result, $alive] = Tasks::run(static function () use ($server): array {
        $session = new Session(H3::connect($server));
        $result = H3Session::send($session, H3::get($server));
        $alive = [];

        for ($check = 0; $check < 40; ++$check) {
            Task::sleep(0.025);
            $alive[] = $session->alive();
        }

        return [$result, $alive];
    });

    expect($result)->toBe([200, [], 'ok'])
        ->and(array_slice($alive, -10))->toBe(array_fill(0, 10, false));
});

it('retransmits a lost request by the connection timer while another request waits for its response', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'slow')->delayed(2_000_000), H3Reply::response(200, [], 'quick')]);
    $get = H3::get($server);
    [$slow, $quick, $elapsed, $dropped] = Tasks::run(static function () use ($server, $get): array {
        $lossy = null;
        $session = new Session(H3::connect($server, static function (string $host, int $port) use (&$lossy): DroppingDatagrams {
            return $lossy = new DroppingDatagrams(UdpDatagrams::open($host, $port));
        }));
        $datagrams = $lossy ?? throw new LogicException('The connection opened no datagrams.');
        $elapsed = 0.0;
        [$slow, $quick] = H3Session::concurrently([
            static fn(): array|Throwable => H3Session::send($session, $get),
            static function () use ($session, $get, $datagrams, &$elapsed): array|Throwable {
                Task::sleep(0.2);
                $datagrams->drop = 1;
                $started = hrtime(true);
                $result = H3Session::send($session, $get);
                $elapsed = (hrtime(true) - $started) / 1e9;

                return $result;
            },
        ]);

        return [$slow, $quick, $elapsed, $datagrams->dropped];
    });

    expect($slow)->toBe([200, [], 'slow'])
        ->and($quick)->toBe([200, [], 'quick'])
        ->and($dropped)->toBe(1)
        ->and($elapsed)->toBeLessThan(1.0);
});

it('retransmits the lost cancellation of a request that timed out while another request waits on the connection', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'slow')->delayed(2_000_000), H3Reply::silent()]);
    $get = H3::get($server);
    [$slow, $cancelled, $events, $dropped] = Tasks::run(static function () use ($server, $get): array {
        $lossy = null;
        $session = new Session(H3::connect($server, static function (string $host, int $port) use (&$lossy): DroppingDatagrams {
            return $lossy = new DroppingDatagrams(UdpDatagrams::open($host, $port));
        }));
        $datagrams = $lossy ?? throw new LogicException('The connection opened no datagrams.');
        $events = [];
        [$slow, $cancelled] = H3Session::concurrently([
            static fn(): array|Throwable => H3Session::send($session, $get),
            static function () use ($session, $get): array|Throwable {
                Task::sleep(0.2);

                return H3Session::send($session, $get, timeout: 0.3);
            },
            static function () use ($server, $datagrams, &$events): void {
                Task::sleep(0.4);
                $datagrams->drop = 2;
                Task::sleep(0.6);
                $events = $server->events();
            },
        ]);

        return [$slow, $cancelled, $events, $datagrams->dropped];
    });

    expect($slow)->toBe([200, [], 'slow'])
        ->and($cancelled instanceof Failure ? $cancelled->failure : $cancelled)->toBe(NetworkFailure::Timeout)
        ->and($dropped)->toBe(2)
        ->and(array_values(array_unique($events, SORT_REGULAR)))->toBe([['STOP_SENDING', 4, 0x10c]]);
});

it('keeps the outcome of a request when resetting its stream afterwards fails', function (H3Reply $reply, Closure $send, int|string $expected): void {
    $server = H3Server::start([$reply]);
    $result = Tasks::run(static function () use ($server, $send): array|Throwable {
        $quic = new SpyQuic(H3::connect($server));
        $quic->resetFailure = new Failure(NetworkFailure::Closed, 'the reset could not be sent');

        return $send(new Session($quic), $server);
    });

    expect($result instanceof Failure ? $result->getMessage() : $result[0])->toBe($expected);
})->with([
    'a response that completes during the upload' => [fn(): H3Reply => H3Reply::response(401)->early(), static fn(Session $session, H3Server $server): array|Throwable => H3Session::send($session, H3Session::post($server), str_repeat('x', 1 << 20)), 401],
    'a request that times out' => [fn(): H3Reply => H3Reply::silent(), static fn(Session $session, H3Server $server): array|Throwable => H3Session::send($session, H3::get($server), timeout: 0.3), 'the timeout passed'],
]);

it('drives the connection once more as a request ends, so the frames it queued last go out without waiting for the next request', function (H3Reply $reply, int|string $outcome, Closure $send): void {
    $server = H3Server::start([$reply]);
    [$result, $calls] = Tasks::run(static function () use ($server, $send): array {
        $quic = new SpyQuic(H3::connect($server));
        $result = $send(new Session($quic), $server);

        return [$result, $quic->calls];
    });

    expect($result instanceof Throwable ? $result::class : $result[0])->toBe($outcome)
        ->and(array_slice($calls, -2))->toBe(['reset', 'process']);
})->with([
    'a reset after an early response' => [fn(): H3Reply => H3Reply::response(401)->early(), 401, static fn(Session $session, H3Server $server): array|Throwable => H3Session::send($session, H3Session::post($server), str_repeat('x', 1 << 20))],
    'a cancellation after a timeout' => [fn(): H3Reply => H3Reply::silent(), Failure::class, static fn(Session $session, H3Server $server): array|Throwable => H3Session::send($session, H3::get($server), timeout: 0.2)],
]);

it('lets only the reader drive the connection when its timer fires while other requests wait', function (): void {
    $server = H3Server::start(array_fill(0, 4, H3Reply::silent()));
    $get = H3::get($server);
    [$results, $processes] = Tasks::run(static function () use ($server, $get): array {
        $quic = new SpyQuic(H3::connect($server));
        $session = new Session($quic);
        $start = hrtime(true);
        $quic->timer = static fn(?float $timer): float => 0.05 - fmod((hrtime(true) - $start) / 1e9, 0.05);
        $before = \count($quic->calls);
        $results = H3Session::concurrently(array_fill(0, 4, static fn(): array|Throwable => H3Session::send($session, $get, timeout: 0.5)));

        return [$results, \count(array_filter(\array_slice($quic->calls, $before), static fn(string $call): bool => $call === 'process'))];
    });

    expect(array_map(static fn(array|Throwable $result): string => $result instanceof Failure ? $result->getMessage() : 'answered', $results))->toBe(array_fill(0, 4, 'the timeout passed'))
        ->and($processes)->toBeLessThan(30);
});

it('wakes the reader when a parked request sends, so the reader reads the connection timer again', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'first')->delayed(300_000), H3Reply::response(200, [], 'second')->delayed(300_000)]);
    $get = H3::get($server);
    [$first, $second, $elapsed] = Tasks::run(static function () use ($server, $get): array {
        [$silent, $kept] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $quic = new SpyQuic(H3::connect($server));
        $session = new Session($quic);
        $started = hrtime(true);
        $results = H3Session::concurrently([
            static function () use ($session, $get, $quic, $silent): array|Throwable {
                $quic->socket = $silent;
                $quic->timer = static fn(?float $timer): ?float => null;

                return H3Session::send($session, $get);
            },
            static function () use ($session, $get, $quic): array|Throwable {
                Task::sleep(0.05);
                $quic->timer = static fn(?float $timer): float => 0.02;

                return H3Session::send($session, $get);
            },
        ]);
        fclose($kept);

        return [...$results, (hrtime(true) - $started) / 1e9];
    });

    expect($first)->toBe([200, [], 'first'])
        ->and($second)->toBe([200, [], 'second'])
        ->and($elapsed)->toBeLessThan(1.0);
});

it('hands the read to a parked request when the reader is cancelled', function (): void {
    $server = H3Server::start([H3Reply::silent(), H3Reply::response(200, [], 'second')->delayed(200_000)]);
    $get = H3::get($server);
    [$results, $closed] = Tasks::run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));
        $results = [];
        $reader = Tasks::spawn(static function () use ($session, $get, &$results): void {
            $results['reader'] = H3Session::send($session, $get);
        });
        Tasks::spawn(static function () use ($session, $get, &$results): void {
            Task::sleep(0.02);
            $results['parked'] = H3Session::send($session, $get);
        });
        Task::sleep(0.05);
        $reader->cancel();

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        return [$results, $session->closed()];
    });

    expect($results['reader'])->toBeInstanceOf(Cancelled::class)
        ->and($results['parked'])->toBe([200, [], 'second'])
        ->and($closed)->toBeFalse();
});

it('fails its reader at once when the connection is closed under it and its kick is woken', function (): void {
    $server = H3Server::start([H3Reply::silent()]);
    $get = H3::get($server);
    [$result, $elapsed] = Tasks::run(static function () use ($server, $get): array {
        [$silent, $kept] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $quic = new SpyQuic(H3::connect($server));
        $kick = new Condition();
        $session = new Session($quic, kick: $kick);
        $quic->socket = $silent;
        $quic->timer = static fn(?float $timer): ?float => null;
        Tasks::spawn(static function () use ($quic, $kick): void {
            Task::sleep(0.05);
            $quic->close(0x100, 'closed by the test');
            $kick->wake();
        });
        $started = hrtime(true);
        $result = H3Session::send($session, $get);
        fclose($kept);

        return [$result, (hrtime(true) - $started) / 1e9];
    });

    expect($result)->toBeInstanceOf(Failure::class)
        ->and($result instanceof Failure ? $result->failure : null)->toBe(NetworkFailure::Closed)
        ->and($elapsed)->toBeLessThan(1.0);
});

it('cancels the stream of a request whose task is torn down with H3_REQUEST_CANCELLED', function (): void {
    $server = H3Server::start([H3Reply::silent()]);
    $get = H3::get($server);

    expect(static fn() => Tasks::run(static function () use ($server, $get): void {
        $session = new Session(H3::connect($server));
        Scope::open(static function (Scope $scope) use ($session, $get): void {
            $scope->spawn(static fn(): array|Throwable => H3Session::send($session, $get));
            Task::sleep(0.05);
            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class);

    expect(H3Session::settled($server->events(...), static fn(array $events): bool => $events !== []))->toBe([['STOP_SENDING', 0, 0x10c]]);
});

it('fails a parked request as Closed and cancels its stream when the reader is cancelled while it stores that request\'s body', function (Closure $sinkFor): void {
    $server = H3Server::start([H3Reply::silent(), H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '6']]) . H3::data('abc') . H3::data('def'), fin: false)]);
    $get = H3::get($server);
    $writing = new Condition();
    [$results, $closed, $stops] = Tasks::run(static function () use ($server, $get, $writing, $sinkFor): array {
        $quic = new SpyQuic(H3::connect($server));
        $session = new Session($quic);
        $results = [];
        $reader = Tasks::spawn(static function () use ($session, $get, &$results): void {
            $results['reader'] = H3Session::send($session, $get, timeout: 2);
        });
        Tasks::spawn(static function () use ($session, $get, $writing, $sinkFor, &$results): void {
            Task::sleep(0.01);
            $results['parked'] = H3Session::send($session, $get, timeout: 2, sinkFor: $sinkFor($writing));
        });
        $writing->wait();
        $reader->cancel();

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        return [$results, $session->closed(), $quic->stops];
    });
    $parked = $results['parked'];

    expect($results['reader'])->toBeInstanceOf(Cancelled::class)
        ->and($parked instanceof Failure ? [$parked->failure, $parked->sent, $parked->getMessage()] : $parked)->toBe([NetworkFailure::Closed, true, 'the response body could not be stored because the task storing it for the shared connection was cancelled'])
        ->and($closed)->toBeFalse()
        ->and($stops)->toEqualCanonicalizing([[4, ErrorCode::RequestCancelled->value], [0, ErrorCode::RequestCancelled->value]])
        ->and(H3Session::settled($server->events(...), static fn(array $events): bool => \count($events) >= 2))->toEqualCanonicalizing([['STOP_SENDING', 4, ErrorCode::RequestCancelled->value], ['STOP_SENDING', 0, ErrorCode::RequestCancelled->value]]);
})->with([
    'while it writes the body' => [static fn(Condition $writing): Closure => WaitingStream::sinkFor(0.2, $writing)],
    'while it opens the stream for the body' => [static fn(Condition $opening): Closure => WaitingStream::sinkOpenedAfter(0.2, $opening)],
]);

it('throws Cancelled to a reader cancelled while it stores its own response body, and cancels its stream once', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '6']]) . H3::data('abc') . H3::data('def'), fin: false)]);
    $get = H3::get($server);
    $writing = new Condition();
    [$result, $stops] = Tasks::run(static function () use ($server, $get, $writing): array {
        $quic = new SpyQuic(H3::connect($server));
        $session = new Session($quic);
        $result = null;
        $reader = Tasks::spawn(static function () use ($session, $get, $writing, &$result): void {
            $result = H3Session::send($session, $get, timeout: 2, sinkFor: WaitingStream::sinkFor(1.0, $writing));
        });
        $writing->wait();
        $reader->cancel();

        while ($result === null) {
            Task::sleep(0.01);
        }

        return [$result, $quic->stops];
    });

    expect($result)->toBeInstanceOf(Cancelled::class)
        ->and($stops)->toBe([[0, ErrorCode::RequestCancelled->value]])
        ->and(H3Session::settled($server->events(...), static fn(array $events): bool => $events !== []))->toBe([['STOP_SENDING', 0, ErrorCode::RequestCancelled->value]]);
});

it('hands a parked body whole to the next reader when the reader is cancelled at the pass it makes for the bytes it stored', function (): void {
    $stored = 16_777_216;
    $body = str_repeat('a', $stored);
    $budget = new Budget();
    $session = new Session(new ScriptedQuic('', H3::headers([[':status', '200']]) . H3::data((string) gzencode($body))), budget: $budget);
    $get = [[':method', 'GET'], [':scheme', 'https'], [':authority', 'example.test'], [':path', '/']];
    $storing = false;
    $sink = static function () use (&$storing, $budget): BodySink {
        return BodySink::open(new FailingStreams(static function (string $filename, string $mode) use (&$storing): StreamInterface {
            return new BlockingStream(new HttpFactory()->createStreamFromFile($filename, $mode), 0, static function () use (&$storing): void {
                $storing = true;
            });
        }), null, null, BodyDecoder::for('gzip'), $budget);
    };
    $results = Tasks::run(static function () use ($session, $get, $sink, &$storing): array {
        $results = [];
        $reader = Tasks::spawn(static function () use ($session, $get, &$results): void {
            $results['reader'] = H3Session::send($session, $get, timeout: 2);
        });
        Tasks::spawn(static function () use ($session, $get, $sink, &$results): void {
            Task::sleep(0.01);
            $results['parked'] = H3Session::send($session, $get, timeout: 2, sinkFor: $sink);
        });
        Tasks::spawn(static function () use ($reader, &$storing): void {
            while (!$storing) {
                Task::pass();
            }

            $reader->cancel();
        });

        while (count($results) < 2) {
            Task::sleep(0.01);
        }

        return $results;
    });
    $parked = $results['parked'];

    expect($results['reader'])->toBeInstanceOf(Cancelled::class)
        ->and(is_array($parked) ? [$parked[0], strlen($parked[2]), md5($parked[2])] : $parked)->toBe([200, $stored, md5($body)])
        ->and($session->closed())->toBeFalse();
});

it('hands a plain response body that arrives at once to its sink in one piece', function (): void {
    $body = str_repeat('b', 1_048_576);
    $writes = 0;
    $sink = static function () use (&$writes): BodySink {
        return BodySink::open(new FailingStreams(static function (string $filename, string $mode) use (&$writes): StreamInterface {
            return new BlockingStream(new HttpFactory()->createStreamFromFile($filename, $mode), 0, static function () use (&$writes): void {
                ++$writes;
            });
        }), null, null, null);
    };
    $session = new Session(new ScriptedQuic(H3::headers([[':status', '200'], ['content-length', '1048576']]) . H3::data($body)));
    $get = [[':method', 'GET'], [':scheme', 'https'], [':authority', 'example.test'], [':path', '/']];

    $result = Tasks::run(static fn(): array|Throwable => H3Session::send($session, $get, sinkFor: $sink));

    expect(is_array($result) ? [$result[0], md5($result[2])] : $result)->toBe([200, md5($body)])
        ->and($writes)->toBe(1);
});
