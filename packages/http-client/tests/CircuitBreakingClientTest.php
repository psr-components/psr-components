<?php

declare(strict_types=1);

use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Http\Client\CircuitBreakingClient;
use PsrComponents\Http\Client\Events\CircuitClosed;
use PsrComponents\Http\Client\Events\CircuitOpened;
use PsrComponents\Http\Client\Exceptions\CircuitOpen;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Log\Testing\FakeLogger;

function breakerClock(): FakeClock
{
    return new FakeClock('2026-12-17T12:00:00+00:00');
}

/**  */
function attempt(CircuitBreakingClient $client, string $uri = 'https://api.example.com/x'): int|string
{
    try {
        return $client->sendRequest(new Request('GET', $uri))->getStatusCode();
    } catch (CircuitOpen) {
        return 'open';
    } catch (NetworkError) {
        return 'network';
    } catch (ResponseError) {
        return 'response';
    }
}

it('opens after consecutive failures and stops sending', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $client = new CircuitBreakingClient($fake, clock: breakerClock());
    $outcomes = array_map(static fn(): int|string => attempt($client), range(1, 6));

    expect($outcomes)->toBe([503, 503, 503, 503, 503, 'open']);
    $fake->assertSent('GET *', 5);
});

it('says which circuit is open and until when', function (): void {
    $fake = new FakeClient();
    $fake->fail('*', NetworkFailure::Connect);
    $client = new CircuitBreakingClient($fake, threshold: 1, cooldown: 30, clock: breakerClock());
    $request = new Request('GET', 'https://api.example.com/x?key=s3cret');
    attempt($client);

    try {
        $client->sendRequest($request);
        $this->fail('Expected CircuitOpen.');
    } catch (CircuitOpen $error) {
        expect($error->request)->toBe($request)
            ->and($error->getRequest())->toBe($request)
            ->and($error->origin)->toBe('https://api.example.com:443')
            ->and($error->until)->toEqual(new DateTimeImmutable('2026-12-17T12:00:30+00:00'))
            ->and($error->getMessage())->toBe('GET https://api.example.com/x was not sent: the circuit for https://api.example.com:443 is open until 2026-12-17T12:00:30+00:00 after repeated failures. Wait until then, or check the server\'s health.');
    }
});

it('counts network errors and gateway responses, and resets on any other response', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(502), new Response(504), new Response(404), new Response(503), NetworkFailure::Timeout, new Response(500), new Response(502)]);
    $client = new CircuitBreakingClient($fake, threshold: 3, clock: breakerClock());

    expect(array_map(static fn(): int|string => attempt($client), range(1, 8)))->toBe([502, 504, 404, 503, 'network', 500, 502, 502]);
});

it('neither counts nor resets on other client exceptions', function (): void {
    $responses = [new Response(503), 'error', new Response(503)];
    $calls = 0;
    $fake = new FakeClient();
    $fake->respond('*', static function () use (&$calls, $responses): Response {
        $next = $responses[min($calls++, 2)];

        return $next instanceof Response ? $next : throw new ResponseError(new Request('GET', 'https://api.example.com/x'), 'bad framing');
    });
    $client = new CircuitBreakingClient($fake, threshold: 2, clock: breakerClock());

    expect(array_map(static fn(): int|string => attempt($client), range(1, 4)))->toBe([503, 'response', 503, 'open']);
});

it('lets one trial request through after the cooldown and closes on success', function (): void {
    $clock = breakerClock();
    $fake = new FakeClient();
    $fake->respond('*', [new Response(503), new Response(200)]);
    $events = new FakeEventDispatcher();
    $client = new CircuitBreakingClient($fake, threshold: 1, cooldown: 30, clock: $clock, dispatcher: $events);

    expect(attempt($client))->toBe(503)
        ->and(attempt($client))->toBe('open');
    $clock->advance(30);

    expect(attempt($client))->toBe(200)
        ->and(attempt($client))->toBe(200)
        ->and($events->dispatched())->toEqual([
            new CircuitOpened('https://api.example.com:443', new DateTimeImmutable('2026-12-17T12:00:30+00:00')),
            new CircuitClosed('https://api.example.com:443'),
        ]);
});

it('reopens when the trial fails', function (): void {
    $clock = breakerClock();
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $events = new FakeEventDispatcher();
    $client = new CircuitBreakingClient($fake, threshold: 2, cooldown: 30, clock: $clock, dispatcher: $events);
    attempt($client);
    attempt($client);
    $clock->advance(30);

    expect(attempt($client))->toBe(503)
        ->and(attempt($client))->toBe('open');
    $events->assertDispatched(CircuitOpened::class, static fn(CircuitOpened $event): bool => $event->until == new DateTimeImmutable('2026-12-17T12:01:00+00:00'));
    $fake->assertSent('GET *', 3);
});

it('keeps the next request as the trial when the trial ends in another client exception', function (): void {
    $clock = breakerClock();
    $calls = 0;
    $fake = new FakeClient();
    $fake->respond('*', static function () use (&$calls): Response {
        return match ($calls++) {
            0 => new Response(503),
            1 => throw new ResponseError(new Request('GET', 'https://api.example.com/x'), 'bad framing'),
            default => new Response(200),
        };
    });
    $client = new CircuitBreakingClient($fake, threshold: 1, clock: $clock);
    attempt($client);
    $clock->advance(30);

    expect(attempt($client))->toBe('response')
        ->and(attempt($client))->toBe(200)
        ->and(attempt($client))->toBe(200);
});

it('keeps one circuit per origin', function (string $failing, string $other, bool $shared): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $client = new CircuitBreakingClient($fake, threshold: 1, clock: breakerClock());
    attempt($client, $failing);

    expect(attempt($client, $other))->toBe($shared ? 'open' : 503);
})->with([
    'default port made explicit' => ['http://a.example/x', 'http://a.example:80/y', true],
    'host case' => ['https://API.example.com/x', 'https://api.example.com/y', true],
    'scheme' => ['http://a.example/x', 'https://a.example/x', false],
    'port' => ['http://a.example/x', 'http://a.example:8080/x', false],
    'host' => ['https://a.example/x', 'https://b.example/x', false],
]);

it('logs a circuit opening as a warning', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $logger = new FakeLogger();
    $client = new CircuitBreakingClient($fake, threshold: 1, clock: breakerClock(), logger: $logger);
    attempt($client);

    $logger->assertLogged('warning', static fn($record): bool => $record->context['origin'] === 'https://api.example.com:443');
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
    'no threshold' => [fn() => new CircuitBreakingClient(new FakeClient(), threshold: 0), 'threshold', 'The threshold option must be 1 or more; got 0. Pass how many failures in a row open the circuit, such as 5.'],
    'zero cooldown' => [fn() => new CircuitBreakingClient(new FakeClient(), cooldown: 0), 'cooldown', 'The cooldown option must be greater than 0; got 0. Pass a number of seconds, such as 30.'],
    'infinite cooldown' => [fn() => new CircuitBreakingClient(new FakeClient(), cooldown: INF), 'cooldown', 'The cooldown option must be a finite number of seconds; got INF. Pass a number of seconds, such as 30.'],
]);

it('forgets the circuits of healthy origins', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET https://bad.example/*', new Response(503));
    $fake->respond('*', new Response(200));
    $client = new CircuitBreakingClient($fake, clock: breakerClock());

    foreach (range(1, 50) as $n) {
        attempt($client, "https://host{$n}.example/x");
    }

    attempt($client, 'https://bad.example/x');
    $circuits = new ReflectionProperty(CircuitBreakingClient::class, 'circuits')->getValue($client);

    expect($circuits)->toBeArray()
        ->and(array_keys($circuits))->toBe(['https://bad.example:443']);
});

it('says until when a request would be refused', function (): void {
    $clock = breakerClock();
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $client = new CircuitBreakingClient($fake, threshold: 1, cooldown: 30, clock: $clock);
    $request = new Request('GET', 'https://api.example.com/x');

    expect($client->openUntil($request))->toBeNull();
    attempt($client);

    expect($client->openUntil($request))->toEqual(new DateTimeImmutable('2026-12-17T12:00:30+00:00'))
        ->and($client->openUntil(new Request('GET', 'https://other.example/x')))->toBeNull();
    $clock->advance(30);

    expect($client->openUntil($request))->toBeNull();
});
