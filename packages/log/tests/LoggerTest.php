<?php

declare(strict_types=1);

use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Log\Exceptions\InvalidLogLevel;
use PsrComponents\Log\Exceptions\StreamNotOpened;
use PsrComponents\Log\Format;
use PsrComponents\Log\Logger;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Tests\Fixtures\Payload;

const LOG_TIME = '2026-12-17T07:14:02.123456+00:00';

/** @return array{Logger, resource} */
function memoryLogger(Format $format = Format::Line, LogLevel $level = LogLevel::Debug): array
{
    $stream = fopen('php://memory', 'w+');

    return [new Logger($stream, $level, $format, new FakeClock(LOG_TIME)), $stream];
}

/** @param resource $stream */
function written($stream): string
{
    rewind($stream);

    return (string) stream_get_contents($stream);
}

/** @param resource $stream */
function decodedContext($stream): array
{
    return json_decode(written($stream), true, flags: JSON_THROW_ON_ERROR)['context'];
}

it('writes a line per record', function (): void {
    [$logger, $stream] = memoryLogger();

    $logger->warning('Retrying in {delay}s', ['delay' => 2]);
    $logger->info('Done');

    expect(written($stream))->toBe(LOG_TIME . " WARNING Retrying in 2s {\"delay\":2}\n" . LOG_TIME . " INFO Done\n");
});

it('writes a JSON object per record', function (): void {
    [$logger, $stream] = memoryLogger(Format::Json);

    $logger->warning('Retrying in {delay}s', ['delay' => 2]);

    expect(written($stream))->toEndWith("\n")
        ->and(json_decode(written($stream), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'time' => LOG_TIME,
            'level' => 'warning',
            'message' => 'Retrying in 2s',
            'context' => ['delay' => 2],
        ]);
});

it('drops records below the minimum level', function (): void {
    [$logger, $stream] = memoryLogger(level: LogLevel::Warning);

    $logger->info('quiet');
    $logger->error('loud');

    expect(written($stream))->toBe(LOG_TIME . " ERROR loud\n")
        ->and(fn() => $logger->log('bogus', 'x'))->toThrow(InvalidLogLevel::class);
});

it('escapes control characters in line output', function (): void {
    [$logger, $stream] = memoryLogger();

    $logger->warning("a\nb\r\x1b[31m\t", ['k' => "x\ny\x1b"]);

    expect(written($stream))->toBe(LOG_TIME . ' WARNING a\nb\r\x1b[31m\t {"k":"x\ny\u001b"}' . "\n");
});

it('describes an exception without its trace', function (Format $format): void {
    [$logger, $stream] = memoryLogger($format);
    $exception = new LogicException('Fail', 3);

    $logger->critical('Uncaught', ['exception' => $exception]);

    $expected = ['class' => 'LogicException', 'message' => 'Fail', 'code' => 3, 'file' => $exception->getFile(), 'line' => $exception->getLine()];
    $line = written($stream);
    $context = $format === Format::Json ? decodedContext($stream) : json_decode(substr($line, (int) strpos($line, '{')), true, flags: JSON_THROW_ON_ERROR);

    expect($context)->toBe(['exception' => $expected]);
})->with([Format::Line, Format::Json]);

it('never fails on context it cannot encode', function (Format $format): void {
    [$logger, $stream] = memoryLogger($format);
    $closed = fopen('php://memory', 'r');
    fclose($closed);
    $deep = ['x'];

    for ($i = 0; $i < 10; $i++) {
        $deep = ['a' => $deep];
    }

    $logger->warning('Crazy context data', [
        'open' => fopen('php://memory', 'r'),
        'closed' => $closed,
        'closure' => fn(): null => null,
        'object' => new stdClass(),
        'json' => new Payload(),
        'utf8' => "\xB1",
        'nan' => NAN,
        'inf' => INF,
        'negative inf' => -INF,
        'date' => new DateTimeImmutable('2026-12-17T07:14:02.5+00:00'),
        'deep' => $deep,
    ]);

    $expectedDeep = '[...]';

    for ($i = 0; $i < 7; $i++) {
        $expectedDeep = ['a' => $expectedDeep];
    }

    $line = written($stream);

    expect(substr_count($line, "\n"))->toBe(1)
        ->and($format === Format::Json ? decodedContext($stream) : json_decode(substr($line, (int) strpos($line, '{')), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'open' => '[resource (stream)]',
            'closed' => '[resource (closed)]',
            'closure' => '[object Closure]',
            'object' => '[object stdClass]',
            'json' => ['a' => 1],
            'utf8' => "\u{FFFD}",
            'nan' => 'NAN',
            'inf' => 'INF',
            'negative inf' => '-INF',
            'date' => '2026-12-17T07:14:02.500000+00:00',
            'deep' => $expectedDeep,
        ]);
})->with([Format::Line, Format::Json]);

it('opens a path and leaves a caller\'s resource open', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'log');
    new Logger($path, clock: new FakeClock(LOG_TIME))->info('one');
    new Logger($path, clock: new FakeClock(LOG_TIME))->info('two');
    $resource = fopen('php://memory', 'w+');
    $logger = new Logger($resource);
    unset($logger);

    expect(file_get_contents($path))->toBe(LOG_TIME . " INFO one\n" . LOG_TIME . " INFO two\n")
        ->and(is_resource($resource))->toBeTrue();

    unlink($path);
});

it('throws when the stream cannot be opened', function (Closure $stream, string $shown, string $reason): void {
    $value = $stream();

    try {
        new Logger($value);
        $this->fail('No exception was thrown.');
    } catch (StreamNotOpened $exception) {
        expect($exception)->toBeInstanceOf(RuntimeException::class)
            ->and($exception->stream)->toBe($shown)
            ->and($exception->getMessage())->toStartWith('Cannot open the log stream "' . addcslashes($shown, "\0..\37\177") . '": ')
            ->and($exception->getMessage())->toContain($reason);
    }
})->with([
    'missing directory' => [fn(): string => sys_get_temp_dir() . '/missing-' . getmypid() . '/app.log', sys_get_temp_dir() . '/missing-' . getmypid() . '/app.log', 'No such file or directory'],
    'empty path' => [fn(): string => '', '', 'the path is empty'],
    'null byte' => [fn(): string => "a\0b", "a\0b", 'must not contain any null bytes'],
    'closed resource' => [function (): mixed {
        $resource = fopen('php://memory', 'r');
        fclose($resource);

        return $resource;
    }, 'resource (closed)', 'pass an open stream or a path'],
    'int' => [fn(): int => 42, 'int', 'pass an open stream or a path'],
]);

it('drops writes to a stream that stopped working', function (): void {
    [$logger, $stream] = memoryLogger();
    fclose($stream);

    $logger->error('lost');

    expect(is_resource($stream))->toBeFalse();
});
