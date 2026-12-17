<?php

declare(strict_types=1);

use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel as PsrLogLevel;
use PsrComponents\Log\Exceptions\InvalidLogLevel;
use PsrComponents\Log\LogLevel;

it('maps every PSR-3 level and orders them by severity', function (string $psr, LogLevel $level, int $severity): void {
    expect(LogLevel::parse($psr))->toBe($level)
        ->and(LogLevel::parse($level))->toBe($level)
        ->and($level->value)->toBe($psr)
        ->and($level->severity())->toBe($severity);
})->with([
    [PsrLogLevel::EMERGENCY, LogLevel::Emergency, 0],
    [PsrLogLevel::ALERT, LogLevel::Alert, 1],
    [PsrLogLevel::CRITICAL, LogLevel::Critical, 2],
    [PsrLogLevel::ERROR, LogLevel::Error, 3],
    [PsrLogLevel::WARNING, LogLevel::Warning, 4],
    [PsrLogLevel::NOTICE, LogLevel::Notice, 5],
    [PsrLogLevel::INFO, LogLevel::Info, 6],
    [PsrLogLevel::DEBUG, LogLevel::Debug, 7],
]);

it('rejects anything that is not a PSR-3 level', function (mixed $level, string $shown): void {
    try {
        LogLevel::parse($level);
        $this->fail('No exception was thrown.');
    } catch (InvalidLogLevel $exception) {
        expect($exception)->toBeInstanceOf(InvalidArgumentException::class)
            ->and($exception->level)->toBe(is_string($level) ? $level : $shown)
            ->and($exception->getMessage())->toBe("\"{$shown}\" is not a PSR-3 log level; use one of emergency, alert, critical, error, warning, notice, info or debug.");
    }
})->with([
    'unknown' => ['invalid level', 'invalid level'],
    'upper case' => ['WARNING', 'WARNING'],
    'empty' => ['', ''],
    'null' => [null, 'null'],
    'int' => [3, 'int'],
    'newline' => ["a\nb", 'a\nb'],
]);
