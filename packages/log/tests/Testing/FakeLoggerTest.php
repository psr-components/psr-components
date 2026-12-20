<?php

declare(strict_types=1);

use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Log\Exceptions\InvalidLogLevel;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\AssertionFailed;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\InvalidExpectation;
use PsrComponents\Log\Testing\Logged;

function retried(): FakeLogger
{
    $logger = new FakeLogger(new FakeClock('2026-12-17T07:14:02+00:00'));
    $logger->warning('Retrying in {delay}s', ['delay' => 2]);
    $logger->warning('Retrying in {delay}s', ['delay' => 4]);
    $logger->info('Done');

    return $logger;
}

it('records every call with its template, context and interpolated message', function (): void {
    $records = retried()->logged();

    expect($records)->toHaveCount(3)
        ->and($records[0])->toBeInstanceOf(Logged::class)
        ->and($records[0]->level)->toBe(LogLevel::Warning)
        ->and($records[0]->template)->toBe('Retrying in {delay}s')
        ->and($records[0]->context)->toBe(['delay' => 2])
        ->and($records[0]->message)->toBe('Retrying in 2s')
        ->and($records[0]->time->format(DATE_ATOM))->toBe('2026-12-17T07:14:02+00:00')
        ->and($records[2]->level)->toBe(LogLevel::Info);
});

it('matches the template, not the interpolated message', function (): void {
    $logger = retried();
    $logger->assertLogged(LogLevel::Warning, 'Retrying in {delay}s');

    expect(fn() => $logger->assertLogged(LogLevel::Warning, 'Retrying in 2s'))->toThrow(
        AssertionFailed::class,
        "Expected a warning record matching \"Retrying in 2s\". Logged:\n- warning \"Retrying in {delay}s\" (Retrying in 2s) {\"delay\":2}\n- warning \"Retrying in {delay}s\" (Retrying in 4s) {\"delay\":4}\n- info \"Done\"",
    );
});

it('matches level, closure and count', function (): void {
    $logger = retried();

    $logger->assertLogged();
    $logger->assertLogged(LogLevel::Warning);
    $logger->assertLogged('warning', times: 2);
    $logger->assertLogged(match: fn(Logged $record): bool => $record->context === ['delay' => 4]);
    $logger->assertLogged(LogLevel::Error, times: 0);
    $logger->assertLogged(LogLevel::Info, 'Done', 1);

    expect(fn() => $logger->assertLogged(LogLevel::Warning, times: 1))->toThrow(AssertionFailed::class, 'Expected 1 warning record, but found 2.')
        ->and(fn() => $logger->assertLogged(LogLevel::Error))->toThrow(AssertionFailed::class, 'Expected an error record. Logged:')
        ->and(fn() => $logger->assertLogged(match: fn(Logged $record): bool => false, times: 3))->toThrow(AssertionFailed::class, 'Expected 3 records matching the given callback, but found 0.')
        ->and(fn() => $logger->assertLogged(times: -1))->toThrow(InvalidExpectation::class, 'The expected number of log records must be zero or greater; got -1.')
        ->and(fn() => new FakeLogger()->assertLogged())->toThrow(AssertionFailed::class, 'Expected a record. Nothing was logged.');
});

it('asserts what was not logged', function (): void {
    $logger = retried();

    $logger->assertNotLogged(LogLevel::Error);
    $logger->assertNotLogged(LogLevel::Warning, 'Retrying in 2s');
    $logger->assertNotLogged(match: fn(Logged $record): bool => $record->level === LogLevel::Debug);
    new FakeLogger()->assertNothingLogged();
    new FakeLogger()->assertNotLogged();

    expect(fn() => $logger->assertNotLogged(LogLevel::Warning, 'Retrying in {delay}s'))->toThrow(AssertionFailed::class, 'Expected no warning records matching "Retrying in {delay}s", but found 2.')
        ->and(fn() => $logger->assertNothingLogged())->toThrow(AssertionFailed::class, "Expected nothing to be logged. Logged:\n- warning");
});

it('rejects an invalid level in assertions', function (): void {
    expect(fn() => retried()->assertLogged('nope'))->toThrow(InvalidLogLevel::class)
        ->and(fn() => retried()->assertNotLogged('nope'))->toThrow(InvalidLogLevel::class)
        ->and(fn() => retried()->log('nope', 'x'))->toThrow(InvalidLogLevel::class);
});

it('forgets records on reset', function (): void {
    $logger = retried();
    $logger->reset();

    expect($logger->logged())->toBe([]);
    $logger->assertNothingLogged();
});

it('rejects a match callback that returns something other than a bool', function (): void {
    $logger = new FakeLogger();
    $logger->info('token {t}', ['t' => 'secret-123']);

    expect(fn() => $logger->assertNotLogged(match: fn(Logged $record): int|false => preg_match('/secret/', $record->message)))
        ->toThrow(InvalidExpectation::class, 'The match callback must return true or false; it returned int.')
        ->and(fn() => $logger->assertLogged(match: fn(Logged $record): string => 'yes'))
        ->toThrow(InvalidExpectation::class, 'The match callback must return true or false; it returned string.');

    try {
        $logger->assertLogged(match: fn(Logged $record): string => 'yes');
    } catch (InvalidExpectation $exception) {
        expect($exception->expectation)->toBe('match');

        return;
    }

    throw new RuntimeException('InvalidExpectation was not thrown.');
});

it('names the argument a negative count came from', function (): void {
    try {
        retried()->assertLogged(times: -1);
    } catch (InvalidExpectation $exception) {
        expect($exception->expectation)->toBe('times');

        return;
    }

    throw new RuntimeException('InvalidExpectation was not thrown.');
});

it('lists records whose context throws while being converted', function (): void {
    $logger = new FakeLogger();
    $logger->info('x', ['b' => new PsrComponents\Log\Tests\Fixtures\Boom()]);

    expect(fn() => $logger->assertNothingLogged())->toThrow(AssertionFailed::class, '{"b":"[object PsrComponents\\\\Log\\\\Tests\\\\Fixtures\\\\Boom]"}');
});

it('escapes line breaks in the records it lists', function (): void {
    $logger = new FakeLogger();
    $logger->info("first\n- error \"forged\"");

    expect(fn() => $logger->assertNothingLogged())->toThrow(AssertionFailed::class, "Logged:\n- info \"first\\n- error \"forged\"\"");
});
