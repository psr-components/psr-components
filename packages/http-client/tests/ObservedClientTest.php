<?php

declare(strict_types=1);

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Http\Client\Events\RequestFailed;
use PsrComponents\Http\Client\Events\RequestSending;
use PsrComponents\Http\Client\Events\ResponseReceived;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\ObservedClient;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\LogRecord;

function observedRequest(): Request
{
    return new Request('POST', 'https://user:pw@api.example.com/items?api_key=k123', ['Authorization' => 'Bearer secret-token', 'X-Tenant' => 'acme', 'Content-Type' => 'text/plain'], 'top-secret-body');
}

/** @return list<string> */
function levels(FakeLogger $logger): array
{
    return array_map(static fn(LogRecord $record): string => $record->level->value, $logger->records());
}

it('dispatches and logs a request and its response', function (): void {
    $fake = new FakeClient();
    $answer = new Response(200);
    $fake->respond('*', $answer);
    $events = new FakeEventDispatcher();
    $logger = new FakeLogger();
    $client = new ObservedClient($fake, $events, $logger);
    $request = observedRequest();

    expect($client->sendRequest($request))->toBe($answer)
        ->and(array_map(get_class(...), $events->dispatched()))->toBe([RequestSending::class, ResponseReceived::class])
        ->and(levels($logger))->toBe(['debug', 'info']);

    [$sending, $received] = $events->dispatched();
    expect($sending)->toBeInstanceOf(RequestSending::class)
        ->and($sending->request)->toBe($request)
        ->and($received)->toBeInstanceOf(ResponseReceived::class)
        ->and($received->request)->toBe($request)
        ->and($received->response)->toBe($answer)
        ->and($received->seconds)->toBeGreaterThanOrEqual(0.0);

    $info = $logger->records()[1];
    expect($info->context)->toMatchArray(['method' => 'POST', 'uri' => 'https://api.example.com/items?api_key=[redacted]', 'status' => 200]);
});

it('logs a 5xx response as a warning', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $logger = new FakeLogger();
    new ObservedClient($fake, logger: $logger)->sendRequest(observedRequest());

    expect(levels($logger))->toBe(['debug', 'warning']);
});

it('dispatches, logs and rethrows a failure', function (): void {
    $fake = new FakeClient();
    $fake->fail('*', NetworkFailure::Timeout);
    $events = new FakeEventDispatcher();
    $logger = new FakeLogger();
    $client = new ObservedClient($fake, $events, $logger);
    $request = observedRequest();
    $thrown = null;

    try {
        $client->sendRequest($request);
    } catch (NetworkError $error) {
        $thrown = $error;
    }

    expect($thrown)->toBeInstanceOf(NetworkError::class)
        ->and(levels($logger))->toBe(['debug', 'warning']);
    $failed = $events->dispatched()[1];
    expect($failed)->toBeInstanceOf(RequestFailed::class)
        ->and($failed->error)->toBe($thrown)
        ->and($failed->request)->toBe($request)
        ->and($failed->seconds)->toBeGreaterThanOrEqual(0.0);
});

it('lets exceptions that are not client exceptions through without a failure event', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', static fn(): never => throw new LogicException('boom'));
    $events = new FakeEventDispatcher();

    expect(fn() => new ObservedClient($fake, $events)->sendRequest(observedRequest()))->toThrow(LogicException::class, 'boom')
        ->and(array_map(get_class(...), $events->dispatched()))->toBe([RequestSending::class]);
});

it('never logs credentials or bodies', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200, ['Set-Cookie' => 'session=abc'], 'response-body'));
    $logger = new FakeLogger();
    new ObservedClient($fake, logger: $logger, redact: ['X-Tenant'])->sendRequest(observedRequest());
    $dump = var_export(array_map(static fn(LogRecord $record): array => [$record->message, $record->context], $logger->records()), true);

    expect($dump)->not->toContain('secret-token')
        ->and($dump)->not->toContain('acme')
        ->and($dump)->not->toContain('k123')
        ->and($dump)->not->toContain('pw@')
        ->and($dump)->not->toContain('top-secret-body')
        ->and($dump)->not->toContain('response-body')
        ->and($dump)->not->toContain('session=abc')
        ->and($logger->records()[0]->context['headers'] ?? null)->toBe([
            'Host' => 'api.example.com',
            'Authorization' => '[redacted]',
            'X-Tenant' => '[redacted]',
            'Content-Type' => 'text/plain',
        ]);
});

it('passes the response through with neither a dispatcher nor a logger', function (): void {
    $fake = new FakeClient();
    $answer = new Response(204);
    $fake->respond('*', $answer);

    expect(new ObservedClient($fake)->sendRequest(observedRequest()))->toBe($answer);
});

it('rejects a redact list that holds something other than header names', function (): void {
    $fake = new FakeClient();

    expect(fn() => new ObservedClient($fake, redact: ['X-Tenant', 3]))
        ->toThrow(InvalidOption::class, 'The redact option must hold only header names; item 1 is int. Pass a list of strings, such as [\'X-Api-Key\'].');
});

it('withholds the message of an exception from another client', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', static fn(RequestInterface $request): never => throw new class ($request) extends RuntimeException implements NetworkExceptionInterface {
        public function __construct(private readonly RequestInterface $request)
        {
            parent::__construct('cURL error 28: Operation timed out for https://user:pw@api.example.com/items?api_key=k123 (see api_key=k123)');
        }

        public function getRequest(): RequestInterface
        {
            return $this->request;
        }
    });
    $logger = new FakeLogger();

    expect(fn() => new ObservedClient($fake, logger: $logger)->sendRequest(observedRequest()))->toThrow(NetworkExceptionInterface::class);
    expect($logger->records()[1]->context['error'])->toStartWith('RuntimeException@anonymous')
        ->and($logger->records()[1]->context['error'])->toEndWith('; its message is not logged because it may hold credentials')
        ->and(var_export($logger->records(), true))->not->toContain('k123')
        ->and(var_export($logger->records(), true))->not->toContain('pw@');
});

it('logs the message of its own exceptions as it is', function (): void {
    $fake = new FakeClient();
    $fake->fail('*', NetworkFailure::Timeout);
    $logger = new FakeLogger();

    try {
        new ObservedClient($fake, logger: $logger)->sendRequest(observedRequest());
    } catch (NetworkError $error) {
        expect($logger->records()[1]->context['error'])->toBe($error->getMessage())
            ->and($error->getMessage())->not->toContain('k123');
    }
});
