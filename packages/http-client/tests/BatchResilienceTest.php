<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Psr\Http\Message\RequestInterface;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Http\Client\CircuitBreakingClient;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Events\CircuitClosed;
use PsrComponents\Http\Client\Events\CircuitOpened;
use PsrComponents\Http\Client\Events\RetryScheduled;
use PsrComponents\Http\Client\Exceptions\CircuitOpen;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\RetryingClient;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use Random\Engine\Mt19937;
use Random\Randomizer;

afterEach(fn() => TestServer::stopAll());

function batchClock(): FakeClock
{
    return new FakeClock('2026-12-17T12:00:00+00:00');
}

function onApi(string $path): Request
{
    return new Request('GET', 'https://api.example.com' . $path);
}

/** @return list<float> */
function retryDelays(FakeEventDispatcher $events): array
{
    return array_values(array_map(
        fn(RetryScheduled $event): float => $event->delay,
        array_filter($events->dispatched(), fn(object $event): bool => $event instanceof RetryScheduled),
    ));
}

it('sleeps a fake clock for each retry without blocking the batch', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/a', [new Response(503), new Response(200)]);
    $fake->respond('GET https://api.example.com/b', [new Response(503), new Response(200)]);
    $clock = batchClock();
    $events = new FakeEventDispatcher();
    $client = new RetryingClient($fake, retries: 1, baseDelay: 5, clock: $clock, dispatcher: $events, randomizer: new Randomizer(new Mt19937(1)));
    $start = hrtime(true);
    $responses = Client::concurrently($client, ['a' => onApi('/a'), 'b' => onApi('/b')]);
    $slept = [];
    $clock->assertSlept(function (float $seconds) use (&$slept): bool {
        $slept[] = $seconds;

        return true;
    });

    expect(array_map(fn(Psr\Http\Message\ResponseInterface $response): int => $response->getStatusCode(), $responses->responses))->toBe(['a' => 200, 'b' => 200])
        ->and(array_map(fn(RequestInterface $request): string => $request->getUri()->getPath(), $fake->sent()))->toBe(['/a', '/b', '/a', '/b'])
        ->and($slept)->toBe(array_map(fn(float $delay): float => round($delay, 6), retryDelays($events)))
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.2);
});

it('overlaps real waits on a clock that cannot sleep', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/a', [new Response(503), new Response(200)]);
    $fake->respond('GET https://api.example.com/b', [new Response(503), new Response(200)]);
    $clock = new class implements ClockInterface {
        #[Override]
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable();
        }
    };
    $events = new FakeEventDispatcher();
    $first = new RetryingClient($fake, retries: 1, baseDelay: 1, clock: $clock, dispatcher: $events, randomizer: new Randomizer(new Mt19937(1)));
    $start = hrtime(true);
    Client::concurrently($first, [onApi('/a'), onApi('/b')]);
    $elapsed = (float) (hrtime(true) - $start) / 1e9;

    $delays = retryDelays($events);

    expect(array_sum($delays) - max($delays))->toBeGreaterThan(0.1)
        ->and($elapsed)->toBeGreaterThanOrEqual(max($delays))->toBeLessThan(array_sum($delays) - 0.06);
});

it('ignores outcomes of requests that started before the circuit opened', function (): void {
    $fast = Reply::with("HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\n\r\n");
    $slow = Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")->delayed(150_000);
    $server = TestServer::start([...array_fill(0, 5, [$fast]), ...array_fill(0, 15, [$slow])]);
    $events = new FakeEventDispatcher();
    $breaker = new CircuitBreakingClient(new Client(connectionsPerOrigin: 20), clock: batchClock(), dispatcher: $events);
    $responses = Client::concurrently($breaker, array_map(fn(int $i): Request => new Request('GET', $server->uri('/' . $i)), range(0, 19)), limit: 20);

    $events->assertDispatched(CircuitOpened::class, times: 1);
    $events->assertNotDispatched(CircuitClosed::class);
    expect($responses->responses)->toHaveCount(20)
        ->and($breaker->openUntil(new Request('GET', $server->uri())))->toBeInstanceOf(DateTimeImmutable::class);
});

it('refuses other requests while a trial request is in flight', function (): void {
    $clock = batchClock();
    $fake = new FakeClient();
    $breaker = null;
    $seen = null;
    $fake->respond('GET https://api.example.com/down', fn() => throw new PsrComponents\Http\Client\Exceptions\NetworkError(onApi('/down'), NetworkFailure::Connect, false, 'refused'));
    $fake->respond('GET https://api.example.com/trial', function () use (&$breaker, &$seen): Response {
        $seen = $breaker?->openUntil(onApi('/other'));
        Loop::running()->sleep(0.05);

        return new Response(200);
    });
    $fake->respond('*', new Response(200));
    $events = new FakeEventDispatcher();
    $breaker = new CircuitBreakingClient($fake, threshold: 1, cooldown: 30, clock: $clock, dispatcher: $events);

    try {
        $breaker->sendRequest(onApi('/down'));
    } catch (Throwable) {
    }

    $clock->advance(31);
    $responses = Client::concurrently($breaker, ['trial' => onApi('/trial'), 'other' => onApi('/other')]);
    $refused = $responses->failures['other'] ?? null;

    expect($refused)->toBeInstanceOf(CircuitOpen::class)
        ->and($refused instanceof CircuitOpen ? [$refused->trial, $refused->until] : [])->toEqual([true, new DateTimeImmutable('2026-12-17T12:00:31+00:00')])
        ->and($refused?->getMessage())->toBe('GET https://api.example.com/other was not sent: a trial request to https://api.example.com:443 is in flight after repeated failures. Wait for it, or check the server\'s health.')
        ->and($seen)->toEqual(new DateTimeImmutable('2026-12-17T12:00:31+00:00'))
        ->and($responses->responses)->toHaveKey('trial')
        ->and($breaker->openUntil(onApi('/other')))->toBeNull();
    $events->assertDispatched(CircuitClosed::class, times: 1);
});

it('lets the next request be the trial when a trial ends without an answer', function (Closure $end): void {
    $clock = batchClock();
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/down', fn() => throw new PsrComponents\Http\Client\Exceptions\NetworkError(onApi('/down'), NetworkFailure::Connect, false, 'refused'));
    $fake->respond('GET https://api.example.com/trial', fn() => $end());
    $fake->respond('GET https://api.example.com/broken', function (): never {
        Loop::running()->sleep(0.01);

        throw new LogicException('a bug elsewhere in the batch');
    });
    $fake->respond('*', new Response(200));
    $breaker = new CircuitBreakingClient($fake, threshold: 1, clock: $clock);

    try {
        $breaker->sendRequest(onApi('/down'));
    } catch (Throwable) {
    }

    $clock->advance(31);

    try {
        Client::concurrently($breaker, [onApi('/trial'), onApi('/broken')]);
    } catch (Throwable) {
    }

    expect($breaker->sendRequest(onApi('/next'))->getStatusCode())->toBe(200);
})->with([
    'a response error' => [fn() => throw new ResponseError(onApi('/trial'), 'malformed')],
    'abandoned by the batch' => [function (): never {
        Loop::running()->sleep(1);

        throw new LogicException('unreachable');
    }],
]);

it('ignores failures of requests that started before the circuit opened', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/slow', function (): Response {
        Loop::running()->sleep(0.05);

        return new Response(503);
    });
    $fake->respond('*', new Response(503));
    $events = new FakeEventDispatcher();
    $breaker = new CircuitBreakingClient($fake, threshold: 1, clock: batchClock(), dispatcher: $events);
    Client::concurrently($breaker, [onApi('/slow'), onApi('/fast')]);

    $events->assertDispatched(CircuitOpened::class, times: 1);
});
