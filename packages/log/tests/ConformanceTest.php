<?php

declare(strict_types=1);

use Psr\Log\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use PsrComponents\Log\Format;
use PsrComponents\Log\Logger;
use PsrComponents\Log\Testing\FakeLogger;
use PsrComponents\Log\Testing\LogRecord;

dataset('loggers', [
    'logger' => function (): array {
        $stream = fopen('php://memory', 'w+');

        return [new Logger($stream, format: Format::Json), function () use ($stream): array {
            rewind($stream);
            $lines = array_filter(explode("\n", (string) stream_get_contents($stream)));

            return array_values(array_map(static function (string $line): string {
                $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

                return $record['level'] . ' ' . $record['message'];
            }, $lines));
        }];
    },
    'fake' => function (): array {
        $logger = new FakeLogger();

        return [$logger, fn(): array => array_map(static fn(LogRecord $record): string => $record->level->value . ' ' . $record->message, $logger->records())];
    },
]);

it('implements PSR-3', function (array $subject): void {
    expect($subject[0])->toBeInstanceOf(LoggerInterface::class);
})->with('loggers');

it('logs at all levels', function (array $subject, string $level): void {
    [$logger, $logs] = $subject;
    $message = "message of level {$level} with context: {user}";

    $logger->{$level}($message, ['user' => 'Bob']);
    $logger->log($level, $message, ['user' => 'Bob']);

    expect($logs())->toBe([
        "{$level} message of level {$level} with context: Bob",
        "{$level} message of level {$level} with context: Bob",
    ]);
})->with('loggers')->with([LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR, LogLevel::WARNING, LogLevel::NOTICE, LogLevel::INFO, LogLevel::DEBUG]);

it('throws on an invalid level', function (array $subject): void {
    expect(fn() => $subject[0]->log('invalid level', 'Foo'))->toThrow(InvalidArgumentException::class);
})->with('loggers');

it('replaces context placeholders', function (array $subject): void {
    [$logger, $logs] = $subject;

    $logger->info('{Message {nothing} {user} {foo.bar} a}', ['user' => 'Bob', 'foo.bar' => 'Bar']);

    expect($logs())->toBe(['info {Message {nothing} Bob Bar a}']);
})->with('loggers');

it('casts a Stringable message', function (array $subject): void {
    [$logger, $logs] = $subject;

    $logger->warning(new class implements Stringable {
        public function __toString(): string
        {
            return 'DUMMY';
        }
    });

    expect($logs())->toBe(['warning DUMMY']);
})->with('loggers');

it('accepts any context', function (array $subject): void {
    [$logger, $logs] = $subject;
    $closed = fopen('php://memory', 'r');
    fclose($closed);

    $logger->warning('Crazy context data', [
        'bool' => true,
        'null' => null,
        'string' => 'Foo',
        'int' => 0,
        'float' => 0.5,
        'nested' => ['with object' => new stdClass()],
        'object' => new DateTime(),
        'resource' => fopen('php://memory', 'r'),
        'closed' => $closed,
    ]);

    expect($logs())->toBe(['warning Crazy context data']);
})->with('loggers');

it('accepts any value under the exception key', function (array $subject): void {
    [$logger, $logs] = $subject;

    $logger->warning('Random message', ['exception' => 'oops']);
    $logger->critical('Uncaught Exception!', ['exception' => new LogicException('Fail')]);

    expect($logs())->toBe(['warning Random message', 'critical Uncaught Exception!']);
})->with('loggers');
