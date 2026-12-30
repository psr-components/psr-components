<?php

declare(strict_types=1);

use PsrComponents\Dns\Events\QuestionAnswered;
use PsrComponents\Dns\Events\QuestionFailed;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Internal\Outcome;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Source;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\Logged;

it('hands a notice and a warning to the logger with their context', function (): void {
    $logger = new FakeLogger();
    $reports = new Reports($logger);
    $reports->notice('The service {service} could not be used.', ['service' => 'mDNSResponder']);
    $reports->warning('The server {server} did not answer.', ['server' => '192.0.2.53:53']);

    expect(array_map(static fn(Logged $logged): array => [$logged->level, $logged->message, $logged->context], $logger->logged()))->toBe([
        [LogLevel::Notice, 'The service mDNSResponder could not be used.', ['service' => 'mDNSResponder']],
        [LogLevel::Warning, 'The server 192.0.2.53:53 did not answer.', ['server' => '192.0.2.53:53']],
    ]);
});

it('says nothing without a logger', function (): void {
    $reports = new Reports();
    $reports->notice('A notice.', []);
    $reports->warning('A warning.', []);

    expect($reports)->toBeInstanceOf(Reports::class);
});

it('dispatches QuestionAnswered for an answered question and logs the same at debug, with the count of records', function (): void {
    $logger = new FakeLogger();
    $events = new FakeEventDispatcher();
    $records = [A::of('example.com', '192.0.2.1'), A::of('example.com', '192.0.2.2')];
    new Reports($logger, $events)->question(new Outcome('example.com', 1, Source::Server, '192.0.2.53:53', 0.25, $records, true));
    $dispatched = $events->dispatched();
    $event = $dispatched[0] ?? null;

    expect($dispatched)->toHaveCount(1)
        ->and($event)->toBeInstanceOf(QuestionAnswered::class)
        ->and($event instanceof QuestionAnswered ? [$event->name, $event->type, $event->source, $event->server, $event->seconds, $event->records, $event->exists] : null)
        ->toBe(['example.com', 1, Source::Server, '192.0.2.53:53', 0.25, $records, true])
        ->and(array_map(static fn(Logged $logged): array => [$logged->level, $logged->message, $logged->context], $logger->logged()))->toBe([
            [LogLevel::Debug, 'server answered example.com (type 1) with 2 records in 0.25 seconds.', ['name' => 'example.com', 'type' => 1, 'source' => 'server', 'server' => '192.0.2.53:53', 'seconds' => 0.25, 'records' => 2, 'exists' => true]],
        ]);
});

it('dispatches QuestionFailed carrying the exception for a failed question and logs the same at debug', function (): void {
    $logger = new FakeLogger();
    $events = new FakeEventDispatcher();
    $failure = new LookupFailed('example.com', 28, [['server' => '192.0.2.53:53', 'outcome' => 'refused']]);
    new Reports($logger, $events)->question(new Outcome('example.com', 28, Source::Server, '192.0.2.53:53', 0.5, failure: $failure));
    $dispatched = $events->dispatched();
    $event = $dispatched[0] ?? null;

    expect($dispatched)->toHaveCount(1)
        ->and($event)->toBeInstanceOf(QuestionFailed::class)
        ->and($event instanceof QuestionFailed ? [$event->name, $event->type, $event->source, $event->server, $event->seconds, $event->exception] : null)
        ->toBe(['example.com', 28, Source::Server, '192.0.2.53:53', 0.5, $failure])
        ->and(array_map(static fn(Logged $logged): array => [$logged->level, $logged->message, $logged->context], $logger->logged()))->toBe([
            [LogLevel::Debug, 'server failed to answer example.com (type 28) after 0.5 seconds.', ['name' => 'example.com', 'type' => 28, 'source' => 'server', 'server' => '192.0.2.53:53', 'seconds' => 0.5, 'exception' => $failure]],
        ]);
});

it('reports nothing of an outcome that has no source', function (): void {
    $logger = new FakeLogger();
    $events = new FakeEventDispatcher();
    $reports = new Reports($logger, $events);
    $reports->question(new Outcome('localhost', 1, null, records: [A::of('localhost', '127.0.0.1')], exists: true));
    $reports->question(new Outcome('name.invalid', 1, null, failure: new LookupFailed('name.invalid', 1, [])));

    $events->assertNothingDispatched();
    $logger->assertNothingLogged();
});

it('reports a question to the dispatcher alone without a logger, to the logger alone without a dispatcher, and to nobody without either', function (): void {
    $logger = new FakeLogger();
    $events = new FakeEventDispatcher();
    $answered = new Outcome('example.com', 1, Source::Server, '192.0.2.53:53', 0.1, exists: true);
    $failed = new Outcome('example.com', 1, Source::Server, '192.0.2.53:53', 0.1, failure: new LookupFailed('example.com', 1, []));

    foreach ([new Reports(events: $events), new Reports($logger), new Reports()] as $reports) {
        $reports->question($answered);
        $reports->question($failed);
    }

    expect(array_map(static fn(object $event): string => $event::class, $events->dispatched()))->toBe([QuestionAnswered::class, QuestionFailed::class])
        ->and(array_map(static fn(Logged $logged): array => [$logged->level, $logged->message], $logger->logged()))->toBe([
            [LogLevel::Debug, 'server answered example.com (type 1) with 0 records in 0.1 seconds.'],
            [LogLevel::Debug, 'server failed to answer example.com (type 1) after 0.1 seconds.'],
        ]);
});
