<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Http3\Session;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Unprocessed;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Http3\H3;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Session;

afterEach(fn() => H3Server::stopAll());

it('fails a request the server resets with H3_REQUEST_REJECTED as Unprocessed and serves the next', function (): void {
    $server = H3Server::start([H3Reply::reset(0x10b), H3Reply::response(200, [], 'next')]);
    $get = H3::get($server);
    [$failed, $next] = new Loop()->run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));

        return [H3Session::send($session, $get), H3Session::send($session, $get)];
    });

    expect($failed)->toBeInstanceOf(Unprocessed::class)
        ->and($failed->getMessage())->toBe('the server refused the request with H3_REQUEST_REJECTED (0x10b) before processing it')
        ->and($next)->toBe([200, [], 'next']);
});

it('fails a request the server resets with another code as Closed, sent, naming the code', function (): void {
    $server = H3Server::start([H3Reply::reset(0x102)]);
    $failed = new Loop()->run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), H3::get($server)));

    expect($failed instanceof Failure ? [$failed->failure, $failed->sent, $failed->getMessage()] : $failed)->toBe([NetworkFailure::Closed, true, 'the server reset the request stream with H3_INTERNAL_ERROR (0x102). Retry the request; if it keeps happening, report it to the server operator.']);
});

it('stops uploading when the server answers early and stops the stream, returns the complete response and serves the next request', function (int $code): void {
    $server = H3Server::start([H3Reply::response(413)->early()->thenStop($code), H3Reply::response(200, [], 'next')]);
    $post = H3Session::post($server);
    $body = str_repeat('x', 2 << 20);
    [$early, $next, $closed] = new Loop()->run(static function () use ($server, $post, $body): array {
        $session = new Session(H3::connect($server));
        $early = H3Session::send($session, $post, $body);

        return [$early, H3Session::send($session, H3::get($server)), $session->closed()];
    });
    $events = H3Session::eventually($server->events(...), static fn(array $events): bool => $events !== []);
    $requests = $server->requests();

    expect($early)->toBe([413, [], ''])
        ->and($next)->toBe([200, [], 'next'])
        ->and($closed)->toBeFalse()
        ->and(strlen($requests[0]['body']))->toBeLessThan(2 << 20)
        ->and(array_map(static fn(array $event): array => [$event[0], $event[1]], $events))->toBe([['RESET_STREAM', 0]])
        ->and($server->connections())->toBe(1);
})->with([
    'H3_NO_ERROR' => [0x100],
    'H3_INTERNAL_ERROR once the response has begun' => [0x102],
    'H3_REQUEST_REJECTED once the response has begun' => [0x10b],
]);

it('fails a request the server stops before any response, and resets its sending side with the same code', function (int $code, string $class, ?array $expected): void {
    $server = H3Server::start([H3Reply::stop($code)->early(), H3Reply::response(200, [], 'next')]);
    $post = H3Session::post($server);
    [$failed, $next] = new Loop()->run(static function () use ($server, $post): array {
        $session = new Session(H3::connect($server));
        $failed = H3Session::send($session, $post, str_repeat('x', 1 << 20));

        return [$failed, H3Session::send($session, H3::get($server))];
    });
    $events = H3Session::eventually($server->events(...), static fn(array $events): bool => \count($events) >= 2);

    expect($failed)->toBeInstanceOf($class)
        ->and($failed instanceof Failure ? [$failed->failure, $failed->sent, $failed->getMessage()] : $failed->getMessage())->toBe($expected ?? 'the server refused the request with H3_REQUEST_REJECTED (0x10b) before processing it')
        ->and($next)->toBe([200, [], 'next'])
        ->and($events)->toEqualCanonicalizing([['RESET_STREAM', 0, $code], ['STOP_SENDING', 0, 0x10c]])
        ->and(strlen($server->requests()[0]['body']))->toBeLessThan(1 << 20);
})->with([
    'H3_REQUEST_REJECTED' => [0x10b, Unprocessed::class, null],
    'H3_INTERNAL_ERROR' => [0x102, Failure::class, [NetworkFailure::Closed, true, 'the server stopped the request stream with H3_INTERNAL_ERROR (0x102) before responding. Retry the request; if it keeps happening, report it to the server operator.']],
]);

it('cancels a response whose sink refuses it mid-body while a concurrent request completes, and reuses the session', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], str_repeat('b', 5 << 20)), H3Reply::response(200, [], 'beside')->delayed(200_000), H3Reply::response(200, [], 'later')]);
    $get = H3::get($server);
    [$results, $later, $closed] = new Loop()->run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));
        $results = H3Session::concurrently([
            static fn(): array|Throwable => H3Session::send($session, $get, sinkFor: H3Session::sink(100_000)),
            static function () use ($session, $get): array|Throwable {
                Loop::running()->sleep(0.05);

                return H3Session::send($session, $get);
            },
        ]);

        return [$results, H3Session::send($session, $get), $session->closed()];
    });

    expect($results[0])->toBeInstanceOf(Malformed::class)
        ->and($results[1])->toBe([200, [], 'beside'])
        ->and($later)->toBe([200, [], 'later'])
        ->and($closed)->toBeFalse()
        ->and($server->connections())->toBe(1)
        ->and(H3Session::eventually($server->events(...), static fn(array $events): bool => \count($events) >= 2))->toEqualCanonicalizing([['RESET_STREAM', 0, 0x10c], ['STOP_SENDING', 0, 0x10c]]);
});

it('raises Timeout when the deadline passes mid-body, cancels the stream and reuses the session', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200']]) . H3::data(str_repeat('b', 100_000)), false), H3Reply::response(200, [], 'later')]);
    $get = H3::get($server);
    [$failed, $later, $closed] = new Loop()->run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));
        $failed = H3Session::send($session, $get, timeout: 0.5);

        return [$failed, H3Session::send($session, $get), $session->closed()];
    });

    expect($failed instanceof Failure ? [$failed->failure, $failed->sent, $failed->getMessage()] : $failed)->toBe([NetworkFailure::Timeout, true, 'the timeout passed'])
        ->and($later)->toBe([200, [], 'later'])
        ->and($closed)->toBeFalse()
        ->and($server->connections())->toBe(1)
        ->and(H3Session::eventually($server->events(...), static fn(array $events): bool => \count($events) >= 2))->toEqualCanonicalizing([['RESET_STREAM', 0, 0x10c], ['STOP_SENDING', 0, 0x10c]]);
});

it('finishes the streams below a GOAWAY ID, fails those at or above it as Unprocessed and opens no stream once draining', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'zero')->delayed(300_000), H3Reply::response(200, [], 'four')->delayed(300_000), H3Reply::silent()->thenGoaway(8)]);
    $get = H3::get($server);
    [$results, $draining, $after, $alive] = new Loop()->run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));
        $results = H3Session::concurrently(array_map(static fn(int $n): Closure => static function () use ($session, $get, $n): array|Throwable {
            Loop::running()->sleep(0.05 * $n);

            return H3Session::send($session, $get);
        }, range(0, 2)));

        return [$results, $session->draining(), H3Session::send($session, $get), $session->alive()];
    });
    $streams = array_column($server->requests(), 'stream');
    sort($streams);

    expect(array_slice($results, 0, 2))->toBe([[200, [], 'zero'], [200, [], 'four']])
        ->and($results[2])->toBeInstanceOf(Unprocessed::class)
        ->and($results[2]->getMessage())->toBe('the server is closing the HTTP/3 connection (GOAWAY) before processing the request')
        ->and($draining)->toBeTrue()
        ->and($after)->toBeInstanceOf(Unprocessed::class)
        ->and($after->getMessage())->toBe('the server is closing the HTTP/3 connection (GOAWAY) before processing the request')
        ->and($alive)->toBeFalse()
        ->and($streams)->toBe([0, 4, 8]);
});

it('fails open requests with the QUIC failure when the server closes the connection, stale only without response bytes', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '100']]) . H3::data('partial'), false), H3Reply::silent()->thenClose(0x101)->delayed(200_000)]);
    $get = H3::get($server);
    [$results, $closed] = new Loop()->run(static function () use ($server, $get): array {
        $session = new Session(H3::connect($server));
        $results = H3Session::concurrently([
            static fn(): array|Throwable => H3Session::send($session, $get),
            static function () use ($session, $get): array|Throwable {
                Loop::running()->sleep(0.05);

                return H3Session::send($session, $get);
            },
        ]);

        return [$results, $session->closed()];
    });
    $outcomes = array_map(static fn(mixed $result): mixed => $result instanceof Failure ? [$result->failure, $result->sent, $result->stale] : $result, $results);

    expect($outcomes)->toBe([[NetworkFailure::Closed, true, false], [NetworkFailure::Closed, true, true]])
        ->and($results[0]->getMessage())->toContain('H3_GENERAL_PROTOCOL_ERROR (0x101)')
        ->and($results[1]->getMessage())->toContain('H3_GENERAL_PROTOCOL_ERROR (0x101)')
        ->and(array_map(static fn(mixed $result): ?string => $result instanceof Throwable ? $result->getPrevious()?->getMessage() : null, $results))->each->toContain('H3_GENERAL_PROTOCOL_ERROR (0x101)')
        ->and($closed)->toBeTrue();
});

it('returns a complete response the server follows at once with CONNECTION_CLOSE', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'body')->thenClose(0x100)]);
    $get = H3::get($server);
    $result = new Loop()->run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), $get));

    expect($result)->toBe([200, [], 'body']);
})->repeat(5);

it('treats a request answered only with an interim response as not yet answered', function (H3Reply $reply, Closure $outcome, mixed $expected): void {
    $server = H3Server::start([$reply]);
    $get = H3::get($server);
    $failed = new Loop()->run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), $get, timeout: 2));

    expect($outcome($failed))->toBe($expected);
})->with([
    'STOP_SENDING H3_REQUEST_REJECTED after a 103' => [
        fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '103']]), false)->thenStop(0x10b),
        static fn(mixed $failed): mixed => $failed instanceof Throwable ? [$failed::class, $failed->getMessage()] : $failed,
        [Unprocessed::class, 'the server refused the request with H3_REQUEST_REJECTED (0x10b) before processing it'],
    ],
    'CONNECTION_CLOSE after a 103' => [
        fn(): H3Reply => H3Reply::raw(H3::headers([[':status', '103']]), false)->thenClose(0x100),
        static fn(mixed $failed): mixed => $failed instanceof Failure ? [$failed->failure, $failed->stale] : $failed,
        [NetworkFailure::Closed, true],
    ],
]);

it('fails a response the server cuts off with CONNECTION_CLOSE as Closed, sent and not stale', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '100']]) . H3::data('partial'), false)->thenClose(0x100)]);
    $get = H3::get($server);
    $failed = new Loop()->run(static fn(): array|Throwable => H3Session::send(new Session(H3::connect($server)), $get));

    expect($failed instanceof Failure ? [$failed->failure, $failed->sent, $failed->stale, $failed->getMessage()] : $failed)->toBe([NetworkFailure::Closed, true, false, 'the server closed the QUIC connection with H3_NO_ERROR (0x100): no reason given. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.']);
})->repeat(3);

it('completes ten concurrent requests over two streams of credit, reporting each grant through onLimit', function (): void {
    $server = H3Server::start(array_map(static fn(int $n): H3Reply => H3Reply::response(200, [], 'reply ' . $n), range(0, 9)), 2);
    $get = H3::get($server);
    [$results, $grants, $samples] = new Loop()->run(static function () use ($server, $get): array {
        $grants = 0;
        $samples = [];
        $session = null;
        $session = new Session(H3::connect($server), onLimit: static function () use (&$grants, &$samples, &$session): void {
            ++$grants;
            $current = $session ?? throw new LogicException('onLimit fired before the session existed.');
            $samples[] = [$current->limit(), $current->streams()];
        });
        $results = H3Session::concurrently(array_fill(0, 10, static function () use ($session, $get, &$samples): array|Throwable {
            $samples[] = [$session->limit(), $session->streams()];
            $result = H3Session::send($session, $get);
            $samples[] = [$session->limit(), $session->streams()];

            return $result;
        }));

        return [$results, $grants, $samples];
    });
    $bodies = array_map(static fn(mixed $result): mixed => is_array($result) ? $result[2] : $result, $results);
    sort($bodies);

    expect($bodies)->toBe(array_map(static fn(int $n): string => 'reply ' . $n, range(0, 9)))
        ->and($grants)->toBeGreaterThanOrEqual(4)
        ->and(array_filter($samples, static fn(array $sample): bool => $sample[0] > 2 + $sample[1]))->toBe([]);
});

it('reports a session as dead after a GOAWAY, a server close or the QUIC idle timeout while idle', function (H3Reply $reply, int $idleTimeoutMs, float $idle): void {
    $server = H3Server::start([$reply], idleTimeoutMs: $idleTimeoutMs);
    [$result, $alive] = new Loop()->run(static function () use ($server, $idle): array {
        $session = new Session(H3::connect($server));
        $result = H3Session::send($session, H3::get($server));
        Loop::running()->sleep($idle);

        return [$result, $session->alive()];
    });

    expect($result)->toBe([200, [], 'ok'])
        ->and($alive)->toBeFalse();
})->with([
    'a GOAWAY' => [fn(): H3Reply => H3Reply::response(200, [], 'ok')->control(H3Session::goaway(4)), 0, 0.0],
    'a server close' => [fn(): H3Reply => H3Reply::response(200, [], 'ok')->thenClose(0x100, 100_000), 0, 0.3],
    'the idle timeout' => [fn(): H3Reply => H3Reply::response(200, [], 'ok'), 150, 0.5],
]);
