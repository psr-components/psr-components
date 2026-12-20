<?php

declare(strict_types=1);

use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Http\Client\Events\CircuitClosed;
use PsrComponents\Http\Client\Events\CircuitOpened;
use PsrComponents\Http\Client\Events\RetryScheduled;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Internal\Observer;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\LogRecord;

it('reports a retry after a response or an exception', function (): void {
    $events = new FakeEventDispatcher();
    $logger = new FakeLogger();
    $observer = new Observer($events, $logger);
    $request = new Request('GET', 'https://api.example.com/x?key=s3cret');
    $response = new Response(503);
    $error = new NetworkError($request, NetworkFailure::Timeout, true, 'timed out');
    $observer->retrying($request, 2, 0.25, $response);
    $observer->retrying($request, 3, 0.5, $error);
    [$first, $second] = $events->dispatched();

    expect($first)->toEqual(new RetryScheduled($request, 2, 0.25, $response))
        ->and($first->cause)->toBe($response)
        ->and($second)->toEqual(new RetryScheduled($request, 3, 0.5, $error))
        ->and(array_map(static fn(LogRecord $record): array => [$record->level->value, $record->context['attempt'], $record->context['delay'], $record->context['reason'], $record->context['uri']], $logger->records()))->toBe([
            ['info', 2, 0.25, 'status 503', 'https://api.example.com/x?key=[redacted]'],
            ['info', 3, 0.5, $error->getMessage(), 'https://api.example.com/x?key=[redacted]'],
        ]);
});

it('reports a circuit opening and closing', function (): void {
    $events = new FakeEventDispatcher();
    $logger = new FakeLogger();
    $observer = new Observer($events, $logger);
    $until = new DateTimeImmutable('2026-12-17T12:00:30+00:00');
    $observer->opened('https://api.example.com:443', $until);
    $observer->closed('https://api.example.com:443');

    expect($events->dispatched())->toEqual([new CircuitOpened('https://api.example.com:443', $until), new CircuitClosed('https://api.example.com:443')])
        ->and(array_map(static fn(LogRecord $record): array => [$record->level->value, $record->context], $logger->records()))->toBe([
            ['warning', ['origin' => 'https://api.example.com:443', 'until' => '2026-12-17T12:00:30+00:00']],
            ['info', ['origin' => 'https://api.example.com:443']],
        ]);
});

it('does nothing without a dispatcher or a logger', function (): void {
    $observer = new Observer(null, null);
    $observer->opened('https://api.example.com:443', new DateTimeImmutable());
    $observer->closed('https://api.example.com:443');

    expect(true)->toBeTrue();
});
