<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Fixtures\BlockingStream;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function slowOk(int $micros): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")->delayed($micros);
}

/**
 * @param array<array-key, Closure(): mixed> $tasks
 * @return array<array-key, mixed>
 */
function together(array $tasks): array
{
    return Scope::all(array_map(static fn(Closure $task): Closure => static function () use ($task): mixed {
        try {
            return $task();
        } catch (Throwable $error) {
            return $error;
        }
    }, $tasks));
}

function secondsSince(int $start): float
{
    return (float) (hrtime(true) - $start) / 1e9;
}

it('overlaps requests sent from the tasks of a scope', function (): void {
    $server = TestServer::start([[slowOk(200_000)], [slowOk(200_000)], [slowOk(200_000)]]);
    $client = new Client();
    $start = hrtime(true);
    $results = together(array_fill(0, 3, fn(): string => (string) $client->sendRequest(new Request('GET', $server->uri()))->getBody()));

    expect(secondsSince($start))->toBeLessThan(0.45)
        ->and($results)->toBe(['ok', 'ok', 'ok']);
});

it('holds requests to one connection when connectionsPerOrigin is 1', function (): void {
    $server = TestServer::start([[slowOk(200_000), slowOk(200_000), slowOk(200_000)]]);
    $client = new Client(connectionsPerOrigin: 1);
    $start = hrtime(true);
    $results = together(array_fill(0, 3, fn(): string => (string) $client->sendRequest(new Request('GET', $server->uri()))->getBody()));

    expect(secondsSince($start))->toBeGreaterThanOrEqual(0.6)
        ->and($results)->toBe(['ok', 'ok', 'ok'])
        ->and(array_map(count(...), $server->connections()))->toBe([3]);
});

it('hands a released connection to a request waiting for one', function (): void {
    $server = TestServer::start([[slowOk(100_000), slowOk(100_000)], [slowOk(100_000), slowOk(100_000)]]);
    $client = new Client(connectionsPerOrigin: 2);
    $results = together(array_fill(0, 4, fn(): int => $client->sendRequest(new Request('GET', $server->uri()))->getStatusCode()));

    expect($results)->toBe([200, 200, 200, 200])
        ->and(array_map(count(...), $server->connections()))->toBe([2, 2]);
});

it('runs a second client on the loop of the first', function (): void {
    $server = TestServer::start([[slowOk(0)], [slowOk(0)]]);
    $inner = new Client();
    $outer = new Client(redirectPolicy: fn(): bool => $inner->sendRequest(new Request('GET', $server->uri('/inner')))->getStatusCode() === 200);
    $redirecting = TestServer::start([[Reply::with("HTTP/1.1 302 Found\r\nLocation: {$server->uri('/next')}\r\nContent-Length: 0\r\n\r\n")]]);
    $response = $outer->sendRequest(new Request('GET', $redirecting->uri()));

    expect($response->getStatusCode())->toBe(200)
        ->and(count($server->received()))->toBe(2);
});

it('times out a request still waiting for a connection', function (): void {
    $busy = TestServer::start([[slowOk(3_000_000)]]);
    $redirecting = TestServer::start([[Reply::with("HTTP/1.1 302 Found\r\nLocation: {$busy->uri('/later')}\r\nContent-Length: 0\r\n\r\n")->delayed(600_000)]]);
    $client = new Client(timeout: 1.0, connectionsPerOrigin: 1);
    $results = together([
        'waiter' => fn() => $client->sendRequest(new Request('GET', $redirecting->uri())),
        'holder' => function () use ($client, $busy) {
            Task::sleep(0.3);

            return $client->sendRequest(new Request('GET', $busy->uri('/held')));
        },
    ]);
    $waiter = $results['waiter'];

    expect($waiter)->toBeInstanceOf(NetworkError::class)
        ->and($waiter instanceof NetworkError ? [$waiter->failure, $waiter->sent, $waiter->getMessage()] : [])->toMatchArray([NetworkFailure::Timeout, false])
        ->and($waiter instanceof NetworkError ? $waiter->getMessage() : '')->toContain('became free before the timeout passed')
        ->and($results['holder'])->toBeInstanceOf(NetworkError::class);
});

it('ends a request at its next wait when a scope timeout passes, and frees its connection', function (): void {
    $server = TestServer::start([[slowOk(1_000_000)], [slowOk(0)]]);
    $client = new Client(connectionsPerOrigin: 1);
    $start = hrtime(true);

    expect(static fn() => Scope::open(static fn() => $client->sendRequest(new Request('GET', $server->uri('/slow'))), timeout: 0.1))->toThrow(TimedOut::class)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/after')))->getBody())->toBe('ok')
        ->and(secondsSince($start))->toBeLessThan(0.6)
        ->and(count($server->connections()))->toBe(2);
});

it('runs a request from a Fiber that is not a task to its end, blocking that Fiber', function (): void {
    $server = TestServer::start([[slowOk(50_000)]]);
    $client = new Client();
    $fiber = new Fiber(static fn(): string => (string) $client->sendRequest(new Request('GET', $server->uri()))->getBody());
    $fiber->start();

    expect($fiber->isTerminated())->toBeTrue()->and($fiber->getReturn())->toBe('ok');
});

it('stalls a request sent under a nested runtime until its timeout when a frozen task holds the only connection', function (): void {
    $server = TestServer::start([[slowOk(2_000_000)], [slowOk(0)]]);
    $client = new Client(timeout: 0.3, connectionsPerOrigin: 1);
    $outcomes = Scope::all([
        'outer' => static function () use ($client, $server): string {
            try {
                $client->sendRequest(new Request('GET', $server->uri('/held')));
            } catch (NetworkError $error) {
                return $error->failure->name;
            }

            return 'answered';
        },
        'inner' => static function () use ($client, $server): string {
            Task::sleep(0.05);

            try {
                new Runtime()->run(static fn() => $client->sendRequest(new Request('GET', $server->uri('/nested'))));
            } catch (NetworkError $error) {
                return $error->failure->name . ': ' . $error->reason;
            }

            return 'answered';
        },
    ]);

    expect($outcomes['inner'])->toStartWith('Timeout: no connection to ')->toEndWith(' became free before the timeout passed')
        ->and($outcomes['outer'])->toBe('Timeout');
});

it('refuses code that suspends its Fiber itself inside a request, naming what the caller can have passed', function (Closure $sent): void {
    [$client, $request] = $sent();
    $thrown = null;

    try {
        $client->sendRequest($request);
    } catch (InvalidOption $error) {
        $thrown = $error;
    }

    expect($thrown?->option)->toBe('redirectPolicy, streamFactory, responseFactory or altSvc')
        ->and($thrown?->getMessage())->toBe("The redirectPolicy, streamFactory, responseFactory or altSvc option or the request's body ran code that suspended its Fiber outside psr-components/async, so the request could not finish. Make that code wait through psr-components/async (Task::sleep(), Io or a Condition) instead.");
})->with([
    'a redirectPolicy, after the request was sent' => [static function (): array {
        $server = TestServer::start([[slowOk(0)]]);
        $redirecting = TestServer::start([[Reply::with("HTTP/1.1 302 Found\r\nLocation: {$server->uri('/next')}\r\nContent-Length: 0\r\n\r\n")]]);

        return [new Client(redirectPolicy: static function (): bool {
            Fiber::suspend();

            return true;
        }), new Request('GET', $redirecting->uri())];
    }],
    'the request body, before the request was sent' => [static function (): array {
        $server = TestServer::start([[slowOk(0)]]);

        return [new Client(), new Request('POST', $server->uri(), [], new BlockingStream(new HttpFactory()->createStream('body'), 0, onRead: static function (): void {
            Fiber::suspend();
        }))];
    }],
]);

it('frees the connection of a request whose task is torn down while it waits for the response', function (): void {
    $server = TestServer::start([[slowOk(1_000_000)], [slowOk(0)]]);
    $client = new Client(timeout: 1.5, connectionsPerOrigin: 1);

    expect(static fn() => Scope::open(static function (Scope $scope) use ($client, $server): void {
        $scope->spawn(static fn() => $client->sendRequest(new Request('GET', $server->uri('/held'))));
        Task::sleep(0.05);
        Fiber::suspend();
    }))->toThrow(ForeignSuspension::class);
    $start = hrtime(true);

    expect((string) $client->sendRequest(new Request('GET', $server->uri('/after')))->getBody())->toBe('ok')
        ->and(secondsSince($start))->toBeLessThan(0.5);
});

it('lets the next request connect when the task of a request that was connecting is torn down', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('no listener');
    $uri = 'https://' . stream_socket_get_name($listener, false) . '/';
    $client = new Client(connectTimeout: 0.3, timeout: 1.0);

    try {
        expect(static fn() => Scope::open(static function (Scope $scope) use ($client, $uri): void {
            $scope->spawn(static fn() => $client->sendRequest(new Request('GET', $uri)));
            Task::sleep(0.05);
            Fiber::suspend();
        }))->toThrow(ForeignSuspension::class);

        expect(static fn() => $client->sendRequest(new Request('GET', $uri)))->toThrow(NetworkError::class, "the TLS handshake with 127.0.0.1 did not finish: connectTimeout's 0.3 seconds ran out. Raise connectTimeout");
    } finally {
        fclose($listener);
    }
});
