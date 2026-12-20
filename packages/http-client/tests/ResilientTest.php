<?php

declare(strict_types=1);

use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Http\Client\CircuitBreakingClient;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Events\RequestSending;
use PsrComponents\Http\Client\Events\RetryScheduled;
use PsrComponents\Http\Client\Exceptions\CircuitOpen;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\RetryingClient;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Log\Testing\FakeLogger;
use Random\Engine\Mt19937;
use Random\Randomizer;

afterEach(fn() => TestServer::stopAll());

function resilientGet(): Request
{
    return new Request('GET', 'https://api.example.com/x');
}

it('retries by default', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [NetworkFailure::Timeout, new Response(200)]);
    $clock = new FakeClock();

    expect(Client::resilient($fake, clock: $clock)->sendRequest(resilientGet())->getStatusCode())->toBe(200);
    $clock->assertSlept(null, 1);
});

it('has no circuit breaker unless asked', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $client = Client::resilient($fake, retries: 0, clock: new FakeClock());

    expect(array_map(static fn(): int => $client->sendRequest(resilientGet())->getStatusCode(), range(1, 6)))->toBe([503, 503, 503, 503, 503, 503]);
});

it('stacks the circuit breaker inside the retries', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $client = Client::resilient($fake, circuitBreaker: true, clock: new FakeClock());

    expect($client->sendRequest(resilientGet())->getStatusCode())->toBe(503)
        ->and($client->sendRequest(resilientGet())->getStatusCode())->toBe(503)
        ->and(fn() => $client->sendRequest(resilientGet()))->toThrow(CircuitOpen::class);
    $fake->assertSent('*', 5);
});

it('observes every attempt, retries included', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(503), new Response(503), new Response(200)]);
    $events = new FakeEventDispatcher();
    Client::resilient($fake, clock: new FakeClock(), dispatcher: $events, randomizer: new Randomizer(new Mt19937(7)))->sendRequest(resilientGet());

    $events->assertDispatched(RequestSending::class, times: 3);
    $events->assertDispatched(RetryScheduled::class, times: 2);
});

it('passes redact to the logs', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));
    $logger = new FakeLogger();
    Client::resilient($fake, clock: new FakeClock(), logger: $logger, redact: ['X-Tenant'])->sendRequest(resilientGet()->withHeader('X-Tenant', 'acme'));

    expect($logger->records()[0]->context['headers']['X-Tenant'] ?? null)->toBe('[redacted]');
});

it('wraps a new Client when given none', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")]]);

    expect((string) Client::resilient()->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('ok');
});

it('defaults the clock and the randomizer instead of accepting null', function (string $class, string $method, string $parameter, string $default): void {
    $reflection = new ReflectionParameter([$class, $method], $parameter);

    expect($reflection->allowsNull())->toBeFalse()
        ->and($reflection->getDefaultValue())->toBeInstanceOf($default);
})->with([
    'resilient clock' => [Client::class, 'resilient', 'clock', SystemClock::class],
    'resilient randomizer' => [Client::class, 'resilient', 'randomizer', Randomizer::class],
    'retrying clock' => [RetryingClient::class, '__construct', 'clock', SystemClock::class],
    'retrying randomizer' => [RetryingClient::class, '__construct', 'randomizer', Randomizer::class],
    'breaker clock' => [CircuitBreakingClient::class, '__construct', 'clock', SystemClock::class],
]);

it('validates redact even without a dispatcher or a logger', function (): void {
    expect(fn() => Client::resilient(new FakeClient(), redact: ['X-Tenant', 42]))->toThrow(InvalidOption::class, 'The redact option must hold only header names; item 1 is int.');
});
