<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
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
    $loop = new Loop();

    return $loop->run(function () use ($loop, $tasks): array {
        $main = Fiber::getCurrent();
        $results = [];

        foreach ($tasks as $key => $task) {
            $loop->spawn(function () use ($loop, $main, $task, $key, &$results, $tasks): void {
                try {
                    $results[$key] = $task();
                } catch (Throwable $error) {
                    $results[$key] = $error;
                }

                if (count($results) === count($tasks)) {
                    $loop->wake($main);
                }
            });
        }

        while (count($results) < count($tasks)) {
            $loop->park();
        }

        return $results;
    });
}

function secondsSince(int $start): float
{
    return (float) (hrtime(true) - $start) / 1e9;
}

it('overlaps requests that share the running loop', function (): void {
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
    $busy = TestServer::start([[slowOk(1_000_000)]]);
    $redirecting = TestServer::start([[Reply::with("HTTP/1.1 302 Found\r\nLocation: {$busy->uri('/later')}\r\nContent-Length: 0\r\n\r\n")->delayed(100_000)]]);
    $client = new Client(timeout: 0.3, connectionsPerOrigin: 1);
    $loop = new Loop();
    $results = together([
        'waiter' => fn() => $client->sendRequest(new Request('GET', $redirecting->uri())),
        'holder' => function () use ($client, $busy) {
            Loop::running()->sleep(0.05);

            return $client->sendRequest(new Request('GET', $busy->uri('/held')));
        },
    ]);
    $waiter = $results['waiter'];

    expect($waiter)->toBeInstanceOf(NetworkError::class)
        ->and($waiter instanceof NetworkError ? [$waiter->failure, $waiter->sent, $waiter->getMessage()] : [])->toMatchArray([NetworkFailure::Timeout, false])
        ->and($waiter instanceof NetworkError ? $waiter->getMessage() : '')->toContain('became free before the timeout passed')
        ->and($results['holder'])->toBeInstanceOf(NetworkError::class);
});
