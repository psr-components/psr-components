<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use PsrComponents\Log\Exceptions\InvalidLogLevel;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\NullLogger;

it('ignores everything but the level', function (): void {
    $logger = new NullLogger();

    expect($logger)->toBeInstanceOf(LoggerInterface::class);

    $logger->emergency('a');
    $logger->alert('a');
    $logger->critical('a');
    $logger->error('a');
    $logger->warning('a');
    $logger->notice('a');
    $logger->info('a');
    $logger->debug('a', ['k' => 'v']);
    $logger->log(LogLevel::Info, 'a');
    $logger->log('info', 'a');

    expect(fn() => $logger->log('nope', 'x'))->toThrow(InvalidLogLevel::class);
});

it('is readonly', function (): void {
    expect(new ReflectionClass(NullLogger::class)->isReadOnly())->toBeTrue();
});
