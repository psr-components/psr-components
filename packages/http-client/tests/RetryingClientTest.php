<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Http\Client\CircuitBreakingClient;
use PsrComponents\Http\Client\Events\RetryScheduled;
use PsrComponents\Http\Client\Exceptions\CircuitOpen;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\RetryingClient;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Client\Tests\Fixtures\BrokenStream;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use Random\Engine\Mt19937;
use Random\IntervalBoundary;
use Random\Randomizer;

function retryClock(): FakeClock
{
    return new FakeClock('2026-12-17T12:00:00+00:00');
}

function retrying(FakeClient $fake, ?FakeClock $clock = null, mixed ...$options): RetryingClient
{
    return new RetryingClient($fake, ...[...$options, 'clock' => $clock ?? retryClock(), 'randomizer' => new Randomizer(new Mt19937(1))]);
}

/** @return list<float> */
function slept(FakeClock $clock): array
{
    $seen = [];
    $clock->assertSlept(static function (float $seconds) use (&$seen): bool {
        $seen[] = $seconds;

        return true;
    }, null);

    return $seen;
}

function outcome(RetryingClient $client, RequestInterface $request): int|string
{
    try {
        return $client->sendRequest($request)->getStatusCode();
    } catch (NetworkError $error) {
        return $error->failure->name;
    }
}

it('retries what is safe to retry', function (array $answers, RequestInterface $request, int|string $expected, int $sent): void {
    $fake = new FakeClient();
    $fake->respond('*', $answers);

    expect(outcome(retrying($fake), $request))->toBe($expected);
    $fake->assertSent('*', $sent);
})->with([
    'timeouts on a GET' => [[NetworkFailure::Timeout, NetworkFailure::Timeout, new Response(200)], new Request('GET', 'https://api.example.com/x'), 200, 3],
    'a failed connect on a POST' => [[NetworkFailure::Connect, new Response(201)], new Request('POST', 'https://api.example.com/x', [], 'a'), 201, 2],
    'a close after sending a POST' => [[NetworkFailure::Closed, new Response(201)], new Request('POST', 'https://api.example.com/x', [], 'a'), 'Closed', 1],
    'a close after sending a POST with an Idempotency-Key' => [[NetworkFailure::Closed, new Response(201)], new Request('POST', 'https://api.example.com/x', ['Idempotency-Key' => 'k1'], 'a'), 201, 2],
    'a 429 on a POST' => [[new Response(429), new Response(201)], new Request('POST', 'https://api.example.com/x', [], 'a'), 201, 2],
    'a 503 on a GET' => [[new Response(503), new Response(200)], new Request('GET', 'https://api.example.com/x'), 200, 2],
    'a 503 on a POST' => [[new Response(503), new Response(201)], new Request('POST', 'https://api.example.com/x', [], 'a'), 503, 1],
    'a 502 on a PUT' => [[new Response(502), new Response(200)], new Request('PUT', 'https://api.example.com/x', [], 'a'), 200, 2],
    'a 504 on a DELETE' => [[new Response(504), new Response(200)], new Request('DELETE', 'https://api.example.com/x'), 200, 2],
    'a 502 on a PATCH' => [[new Response(502), new Response(200)], new Request('PATCH', 'https://api.example.com/x', [], 'a'), 502, 1],
    'a 500' => [[new Response(500), new Response(200)], new Request('GET', 'https://api.example.com/x'), 500, 1],
    'a 404' => [[new Response(404), new Response(200)], new Request('GET', 'https://api.example.com/x'), 404, 1],
    'a body that cannot be sent again' => [[new Response(429), new Response(200)], new Request('PUT', 'https://api.example.com/x', [], new UnsizedStream('payload')), 429, 1],
    'a body that cannot be sent again and reports no bytes' => [[new Response(429), new Response(200)], new Request('PUT', 'https://api.example.com/x', [], new UnsizedStream('payload', 0)), 429, 1],
    'a foreign pipe reporting no bytes on a GET' => [[new Response(429), new Response(200)], new Request('GET', 'https://api.example.com/x', [], new UnsizedStream('', 0)), 200, 2],
    'a foreign pipe reporting no bytes on a HEAD' => [[new Response(503), new Response(200)], new Request('HEAD', 'https://api.example.com/x', [], new UnsizedStream('', 0)), 200, 2],
    'a foreign pipe reporting no bytes on an OPTIONS' => [[NetworkFailure::Timeout, new Response(200)], new Request('OPTIONS', 'https://api.example.com/x', [], new UnsizedStream('', 0)), 200, 2],
    'a foreign pipe reporting no bytes on a TRACE' => [[new Response(429), new Response(200)], new Request('TRACE', 'https://api.example.com/x', [], new UnsizedStream('', 0)), 200, 2],
    'a foreign pipe reporting no bytes on a DELETE' => [[new Response(429), new Response(200)], new Request('DELETE', 'https://api.example.com/x', [], new UnsizedStream('', 0)), 429, 1],
    'a foreign pipe reporting no bytes on a GET with a length' => [[new Response(429), new Response(200)], new Request('GET', 'https://api.example.com/x', ['Content-Length' => '5'], new UnsizedStream('hello', 0)), 429, 1],
    'a foreign pipe of unknown size on a GET' => [[new Response(429), new Response(200)], new Request('GET', 'https://api.example.com/x', [], new UnsizedStream('hello')), 429, 1],
]);

it('never retries request or response errors', function (Closure $throw): void {
    $calls = 0;
    $fake = new FakeClient();
    $fake->respond('*', static function (RequestInterface $request) use (&$calls, $throw): never {
        ++$calls;
        $throw($request);
    });

    expect(fn() => retrying($fake)->sendRequest(new Request('GET', 'https://api.example.com/x')))->toThrow(Psr\Http\Client\ClientExceptionInterface::class)
        ->and($calls)->toBe(1);
})->with([
    'request error' => [static fn(RequestInterface $request): never => throw new RequestError($request, 'bad')],
    'response error' => [static fn(RequestInterface $request): never => throw new ResponseError($request, 'bad')],
]);

it('returns the last response or rethrows the last exception when the retries run out', function (): void {
    $fake = new FakeClient();
    $last = new Response(503);
    $fake->respond('GET https://api.example.com/a', [new Response(503), new Response(503), $last]);
    $fake->fail('GET https://api.example.com/b', NetworkFailure::Timeout);

    expect(retrying($fake, null, retries: 2)->sendRequest(new Request('GET', 'https://api.example.com/a')))->toBe($last);

    try {
        retrying($fake, null, retries: 2)->sendRequest(new Request('GET', 'https://api.example.com/b'));
        $this->fail('Expected NetworkError.');
    } catch (NetworkError $error) {
        expect($error->failure)->toBe(NetworkFailure::Timeout);
    }

    $fake->assertSent('GET https://api.example.com/b', 3);
});

it('waits with full jitter, capped at maxDelay', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $clock = retryClock();
    retrying($fake, $clock, retries: 5, baseDelay: 0.5, maxDelay: 2.0)->sendRequest(new Request('GET', 'https://api.example.com/x'));
    $random = new Randomizer(new Mt19937(1));
    $expected = array_map(static fn(float $cap): float => round($random->getFloat(0, $cap, IntervalBoundary::ClosedClosed), 6), [0.5, 1.0, 2.0, 2.0, 2.0]);

    expect(slept($clock))->toBe($expected);
});

it('honours Retry-After', function (string $retryAfter, float $slept): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(429, ['Retry-After' => $retryAfter]), new Response(200)]);
    $clock = retryClock();

    expect(retrying($fake, $clock)->sendRequest(new Request('GET', 'https://api.example.com/x'))->getStatusCode())->toBe(200)
        ->and(slept($clock))->toBe([$slept]);
})->with([
    'seconds' => ['2', 2.0],
    'a date' => ['Thu, 17 Dec 2026 12:00:05 GMT', 5.0],
    'a past date' => ['Thu, 17 Dec 2026 11:00:00 GMT', 0.0],
]);

it('falls back to backoff for a Retry-After it cannot read', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(429, ['Retry-After' => 'soon']), new Response(200)]);
    $clock = retryClock();
    retrying($fake, $clock)->sendRequest(new Request('GET', 'https://api.example.com/x'));
    $expected = round(new Randomizer(new Mt19937(1))->getFloat(0, 0.5, IntervalBoundary::ClosedClosed), 6);

    expect(slept($clock))->toBe([$expected]);
});

it('returns the response when Retry-After asks for more than maxDelay', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(429, ['Retry-After' => '120']), new Response(200)]);
    $clock = retryClock();

    expect(retrying($fake, $clock, maxDelay: 30.0)->sendRequest(new Request('GET', 'https://api.example.com/x'))->getStatusCode())->toBe(429);
    $clock->assertNothingSlept();
});

it('stops retrying when the next wait would pass maxElapsed', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(429, ['Retry-After' => '0.6']), new Response(429, ['Retry-After' => '0.6']), new Response(200)]);
    $clock = retryClock();

    expect(retrying($fake, $clock, maxElapsed: 1.0)->sendRequest(new Request('GET', 'https://api.example.com/x'))->getStatusCode())->toBe(429)
        ->and(slept($clock))->toBe([0.6]);
    $fake->assertSent('*', 2);
});

it('rewinds the body before each retry', function (): void {
    $bodies = [];
    $fake = new FakeClient();
    $fake->respond('*', static function (RequestInterface $request) use (&$bodies): Response {
        $bodies[] = $request->getBody()->getContents();

        return new Response(count($bodies) < 3 ? 503 : 200);
    });

    expect(retrying($fake)->sendRequest(new Request('PUT', 'https://api.example.com/x', [], 'payload'))->getStatusCode())->toBe(200)
        ->and($bodies)->toBe(['payload', 'payload', 'payload']);
});

it('stops retrying when the body cannot be rewound', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(503), new Response(200)]);

    expect(retrying($fake)->sendRequest(new Request('PUT', 'https://api.example.com/x', [], new BrokenStream('payload', ['rewind'])))->getStatusCode())->toBe(503);
    $fake->assertSent('*', 1);
});

it('returns the last real outcome when the circuit opens mid-retry', function (): void {
    $first = new Response(503);
    $calls = 0;
    $fake = new FakeClient();
    $fake->respond('*', static function (RequestInterface $request) use (&$calls, $first): Response {
        return ++$calls === 1 ? $first : throw new CircuitOpen($request, 'https://api.example.com:443', new DateTimeImmutable());
    });

    expect(retrying($fake)->sendRequest(new Request('GET', 'https://api.example.com/x')))->toBe($first);
});

it('rethrows the last real exception when the circuit opens mid-retry', function (): void {
    $calls = 0;
    $fake = new FakeClient();
    $fake->respond('*', static function (RequestInterface $request) use (&$calls): never {
        throw ++$calls === 1 ? new NetworkError($request, NetworkFailure::Connect, false, 'refused') : new CircuitOpen($request, 'https://api.example.com:443', new DateTimeImmutable());
    });

    expect(fn() => retrying($fake)->sendRequest(new Request('GET', 'https://api.example.com/x')))->toThrow(NetworkError::class);
});

it('lets CircuitOpen through on the first attempt', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', static fn(RequestInterface $request): never => throw new CircuitOpen($request, 'https://api.example.com:443', new DateTimeImmutable()));
    $clock = retryClock();

    expect(fn() => retrying($fake, $clock)->sendRequest(new Request('GET', 'https://api.example.com/x')))->toThrow(CircuitOpen::class);
    $clock->assertNothingSlept();
});

it('treats a network exception from another client as possibly sent', function (): void {
    $calls = 0;
    $fake = new FakeClient();
    $fake->respond('*', static function (RequestInterface $request) use (&$calls): Response {
        if (++$calls === 1) {
            throw new class ($request) extends RuntimeException implements Psr\Http\Client\NetworkExceptionInterface {
                public function __construct(private readonly RequestInterface $request)
                {
                    parent::__construct('reset');
                }

                public function getRequest(): RequestInterface
                {
                    return $this->request;
                }
            };
        }

        return new Response(200);
    });

    expect(fn() => retrying($fake)->sendRequest(new Request('POST', 'https://api.example.com/x', [], 'a')))->toThrow(Psr\Http\Client\NetworkExceptionInterface::class);
    expect(retrying($fake)->sendRequest(new Request('GET', 'https://api.example.com/x'))->getStatusCode())->toBe(200);
});

it('dispatches RetryScheduled before each retry', function (): void {
    $fake = new FakeClient();
    $first = new Response(503);
    $fake->respond('*', [$first, NetworkFailure::Timeout, new Response(200)]);
    $events = new FakeEventDispatcher();
    retrying($fake, null, dispatcher: $events)->sendRequest(new Request('GET', 'https://api.example.com/x'));
    $scheduled = array_values(array_filter($events->dispatched(), static fn(object $event): bool => $event instanceof RetryScheduled));

    expect(array_map(static fn(RetryScheduled $event): int => $event->attempt, $scheduled))->toBe([2, 3])
        ->and($scheduled[0]->cause)->toBe($first)
        ->and($scheduled[1]->cause)->toBeInstanceOf(NetworkError::class)
        ->and($scheduled[0]->delay)->toBeGreaterThanOrEqual(0.0);
});

it('never sleeps for real with a fake clock', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $started = hrtime(true);
    retrying($fake, null, retries: 6, baseDelay: 10.0, maxDelay: 30.0, maxElapsed: 300.0)->sendRequest(new Request('GET', 'https://api.example.com/x'));

    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(0.5);
});

it('rejects options it cannot honour', function (Closure $make, string $option, string $message): void {
    try {
        $make();
        $this->fail('Expected InvalidOption.');
    } catch (InvalidOption $error) {
        expect($error->option)->toBe($option)
            ->and($error->getMessage())->toBe($message);
    }
})->with([
    'negative retries' => [fn() => new RetryingClient(new FakeClient(), retries: -1), 'retries', 'The retries option must be 0 or more; got -1. Pass 0 to send each request once.'],
    'zero baseDelay' => [fn() => new RetryingClient(new FakeClient(), baseDelay: 0), 'baseDelay', 'The baseDelay option must be greater than 0; got 0. Pass a number of seconds, such as 0.5.'],
    'infinite baseDelay' => [fn() => new RetryingClient(new FakeClient(), baseDelay: INF), 'baseDelay', 'The baseDelay option must be a finite number of seconds; got INF. Pass a number of seconds, such as 0.5.'],
    'maxDelay under baseDelay' => [fn() => new RetryingClient(new FakeClient(), baseDelay: 2, maxDelay: 1), 'maxDelay', 'The maxDelay option must be at least baseDelay, 2; got 1. Pass a number of seconds, such as 30.'],
    'infinite maxDelay' => [fn() => new RetryingClient(new FakeClient(), maxDelay: INF), 'maxDelay', 'The maxDelay option must be a finite number of seconds; got INF. Pass a number of seconds, such as 30.'],
    'zero maxElapsed' => [fn() => new RetryingClient(new FakeClient(), maxElapsed: 0), 'maxElapsed', 'The maxElapsed option must be greater than 0; got 0. Pass a number of seconds, such as 60.'],
    'NAN maxElapsed' => [fn() => new RetryingClient(new FakeClient(), maxElapsed: NAN), 'maxElapsed', 'The maxElapsed option must be a finite number of seconds; got NAN. Pass a number of seconds, such as 60.'],
]);

it('does not wait for a circuit that stays open past the delay', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(503), new Response(200)]);
    $clock = retryClock();
    $events = new FakeEventDispatcher();
    $client = new RetryingClient(new CircuitBreakingClient($fake, threshold: 1, cooldown: 30, clock: $clock), clock: $clock, dispatcher: $events);

    expect($client->sendRequest(new Request('GET', 'https://api.example.com/x'))->getStatusCode())->toBe(503);
    $clock->assertNothingSlept();
    $events->assertNotDispatched(RetryScheduled::class);
    $fake->assertSent('*', 1);
});

it('waits for a circuit whose cooldown ends before the delay does', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(503, ['Retry-After' => '1']), new Response(200)]);
    $clock = retryClock();
    $client = new RetryingClient(new CircuitBreakingClient($fake, threshold: 1, cooldown: 0.5, clock: $clock), clock: $clock);

    expect($client->sendRequest(new Request('GET', 'https://api.example.com/x'))->getStatusCode())->toBe(200);
    $clock->assertSlept(1, 1);
});

it('counts attempt time to the millisecond, so delays that add up to maxElapsed still run', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(429, ['Retry-After' => '0.5']), new Response(429, ['Retry-After' => '0.5']), new Response(200)]);
    $clock = retryClock();

    expect(retrying($fake, $clock, maxElapsed: 1.0)->sendRequest(new Request('GET', 'https://api.example.com/x'))->getStatusCode())->toBe(200)
        ->and(slept($clock))->toBe([0.5, 0.5]);
});
