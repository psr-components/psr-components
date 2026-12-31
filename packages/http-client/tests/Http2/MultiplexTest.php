<?php

declare(strict_types=1);

use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Exchange;
use PsrComponents\Http\Client\Internal\Fields\Primitives;
use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Resolvers;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function h2Connection(TestServer $server): Connection
{
    return Connector::open(new Request('GET', $server->uri())->getUri(), new Tls(), Resolvers::shared(), 5, Deadline::in(5), Http2::PriorKnowledge);
}

function multiplexed(TestServer $server, array $requests, ?Connection $connection = null, ?Closure $meanwhile = null): array
{
    return Tasks::run(static function () use ($server, $requests, $connection, $meanwhile): array {
        $connection ??= h2Connection($server);
        $exchange = new Exchange(new HttpFactory(), new HttpFactory(), true);
        $results = [];

        foreach ($requests as $key => [$request, $timeout]) {
            Tasks::spawn(static function () use ($exchange, $connection, $request, $timeout, $key, &$results): void {
                try {
                    $results[$key] = $exchange->send($request, $connection, Deadline::in($timeout));
                } catch (Throwable $error) {
                    $results[$key] = $error;
                }
            });
        }

        while (count($results) < count($requests)) {
            Task::sleep(0.005);

            if ($meanwhile instanceof Closure) {
                $meanwhile($connection);
            }
        }

        return [$results, $connection];
    });
}

it('never indexes credential headers on a connection that has no session yet', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'ok'))]]);
    $response = Tasks::run(static fn() => new Exchange(new HttpFactory(), new HttpFactory(), true, credentials: ['x-jfrog-art-api'])
        ->send(new Request('GET', $server->uri(), ['X-JFrog-Art-Api' => 'k1']), h2Connection($server), Deadline::in(5)));
    $headers = streamFrames($server, FrameType::Headers);

    expect((string) $response->getBody())->toBe('ok')
        ->and(Frames::unpad($headers[0]))->toContain("\x10" . Primitives::string('x-jfrog-art-api') . Primitives::string('k1'));
});

function streamFrames(TestServer $server, FrameType $type): array
{
    return array_values(array_filter($server->frames()[0] ?? [], static fn(Frame $frame): bool => $frame->type === $type));
}

it('runs several streams at once on one connection', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2(H2::response(1, 200, [], 'a'))->delayed(200_000),
        Reply::h2(H2::response(3, 200, [], 'b'))->delayed(200_000),
        Reply::h2(H2::response(5, 200, [], 'c'))->delayed(200_000),
    ]]);
    $start = hrtime(true);
    [$results] = multiplexed($server, ['a' => [new Request('GET', $server->uri('/a')), 5], 'b' => [new Request('GET', $server->uri('/b')), 5], 'c' => [new Request('GET', $server->uri('/c')), 5]]);

    expect((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.45)
        ->and(array_map(static fn($response): string => (string) $response->getBody(), $results))->toEqual(['a' => 'a', 'b' => 'b', 'c' => 'c'])
        ->and(array_column($server->requests()[0], 'stream'))->toBe([1, 3, 5])
        ->and($server->frames())->toHaveCount(1);
});

it('routes interleaved frames to their streams', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2(''),
        Reply::h2(''),
        Reply::h2(H2::headers(1, [':status' => '200']) . H2::headers(3, [':status' => '201']) . H2::headers(5, [':status' => '202']) . H2::data(5, 'five', false) . H2::data(1, 'one', false) . H2::data(3, 'three') . H2::data(5, '!') . H2::data(1, '!')),
    ]]);
    [$results] = multiplexed($server, [[new Request('GET', $server->uri('/1')), 5], [new Request('GET', $server->uri('/3')), 5], [new Request('GET', $server->uri('/5')), 5]]);
    ksort($results);

    expect(array_map(static fn($response): array => [$response->getStatusCode(), (string) $response->getBody()], $results))->toEqual([[200, 'one!'], [201, 'three'], [202, 'five!']]);
});

it('takes large responses on several streams without waiting for the window', function (): void {
    $big = static fn(string $byte): string => str_repeat($byte, 3_145_728);
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2(''),
        Reply::h2(''),
        Reply::h2(H2::response(1, 200, [], $big('a')) . H2::response(3, 200, [], $big('b')) . H2::response(5, 200, [], $big('c'))),
    ]]);
    [$results] = multiplexed($server, [[new Request('GET', $server->uri()), 10], [new Request('GET', $server->uri()), 10], [new Request('GET', $server->uri()), 10]]);
    ksort($results);
    $updates = array_map(static fn(Frame $frame): array => [$frame->stream, Frames::parseWindowUpdate($frame)], streamFrames($server, FrameType::WindowUpdate));

    expect(array_map(static fn($response): string => (string) $response->getBody(), $results))->toBe([$big('a'), $big('b'), $big('c')])
        ->and($updates)->toContain([0, 8_388_608], [1, 2_097_152], [3, 2_097_152], [5, 2_097_152]);
});

it('waits for the window while sending a body, even when SETTINGS makes it negative', function (bool $shrink): void {
    $body = random_bytes(200_000);
    $first = $shrink ? H2::settings([4 => 1000]) . H2::windowUpdate(0, 300_000) . H2::windowUpdate(1, 100_000) : H2::windowUpdate(0, 300_000) . H2::windowUpdate(1, 300_000);
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2($first)->afterData(65_535),
        Reply::h2(H2::windowUpdate(1, 99_000))->afterData(101_000),
        Reply::h2(H2::response(1, 200, [], 'done')),
    ]]);
    [$results] = multiplexed($server, [[new Request('POST', $server->uri(), [], $body), 5]]);
    $sizes = array_map(static fn(Frame $frame): int => strlen($frame->payload), streamFrames($server, FrameType::Data));

    expect((string) $results[0]->getBody())->toBe('done')
        ->and($server->requests()[0][0]['data'])->toBe($body)
        ->and(array_sum(array_slice($sizes, 0, 4)))->toBe(65_535)
        ->and(array_sum($sizes))->toBe(200_000);
})->with(['by WINDOW_UPDATE' => [false], 'after SETTINGS lowers the window' => [true]]);

it('fails only the stream whose deadline passes and cancels it', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2(''),
        Reply::h2(''),
        Reply::h2(H2::response(3, 200, [], 'b') . H2::response(5, 200, [], 'c')),
    ]]);
    [$results, $connection] = multiplexed($server, ['slow' => [new Request('GET', $server->uri('/slow')), 0.3], 'b' => [new Request('GET', $server->uri('/b')), 5], 'c' => [new Request('GET', $server->uri('/c')), 5]]);

    expect($results['slow'])->toBeInstanceOf(NetworkError::class)
        ->and($results['slow']->failure)->toBe(NetworkFailure::Timeout)
        ->and((string) $results['b']->getBody())->toBe('b')
        ->and((string) $results['c']->getBody())->toBe('c')
        ->and(array_map(static fn(Frame $frame): array => [$frame->stream, Frames::parseRst($frame)], streamFrames($server, FrameType::RstStream)))->toBe([[1, ErrorCode::Cancel]])
        ->and($connection->reusable)->toBeTrue();
});

it('times out a stream while another reads the socket', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2(''),
        Reply::h2(H2::headers(1, [':status' => '200']) . H2::data(1, 'x', false)),
        Reply::h2(H2::data(1, 'y'))->afterData(0)->delayed(500_000),
    ]]);
    [$results] = multiplexed($server, ['long' => [new Request('GET', $server->uri('/long')), 5], 'short' => [new Request('GET', $server->uri('/short')), 0.2]]);

    expect((string) $results['long']->getBody())->toBe('xy')
        ->and($results['short']->failure)->toBe(NetworkFailure::Timeout)
        ->and(array_map(static fn(Frame $frame): array => [$frame->stream, Frames::parseRst($frame)], streamFrames($server, FrameType::RstStream)))->toBe([[3, ErrorCode::Cancel]]);
});

it('cancels the streams of abandoned tasks and leaves the connection usable', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2(H2::headers(1, [':status' => '200'])),
        Reply::h2(''),
        Reply::h2(H2::response(5, 200, [], 'after')),
    ]]);
    $kept = null;

    try {
        multiplexed($server, [[new Request('GET', $server->uri()), 5], [new Request('GET', $server->uri()), 5]], meanwhile: static function (Connection $connection) use (&$kept): never {
            $kept = $connection;
            usleep(100_000);

            throw new LogicException('a bug in the batch');
        });
    } catch (LogicException) {
    }

    [$results] = multiplexed($server, [[new Request('GET', $server->uri('/after')), 5]], $kept);
    $resets = array_map(static fn(Frame $frame): array => [$frame->stream, Frames::parseRst($frame)], streamFrames($server, FrameType::RstStream));
    usort($resets, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

    expect($resets)->toBe([[1, ErrorCode::Cancel], [3, ErrorCode::Cancel]])
        ->and((string) $results[0]->getBody())->toBe('after');
});

it('reports its open streams, stream limit, and whether it drains or closed', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings([3 => 50])),
        Reply::h2(''),
        Reply::h2(H2::response(1, 200) . H2::response(3, 200) . H2::goaway(3, ErrorCode::NoError))->delayed(100_000),
    ]]);
    $seen = [];
    [, $connection] = multiplexed($server, [[new Request('GET', $server->uri()), 5], [new Request('GET', $server->uri()), 5]], meanwhile: static function (Connection $connection) use (&$seen): void {
        $session = $connection->session;

        if ($session !== null) {
            $seen[] = [$session->streams(), $session->limit(), $session->draining(), $session->closed()];
        }
    });

    expect([$seen[0][0], $seen[0][2], $seen[0][3]])->toBe([2, false, false])
        ->and([$connection->session?->streams(), $connection->session?->limit(), $connection->session?->draining(), $connection->session?->closed()])->toBe([0, 50, true, false]);
});
