<?php

declare(strict_types=1);

use PsrComponents\Dns\Internal\Reports;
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
