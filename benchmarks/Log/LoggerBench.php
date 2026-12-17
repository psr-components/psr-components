<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Log;

use Generator;
use InvalidArgumentException;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use Monolog\Processor\PsrLogMessageProcessor;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\Log\LoggerInterface;
use PsrComponents\Log\Format;
use PsrComponents\Log\Logger;
use PsrComponents\Log\LogLevel;
use RuntimeException;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class LoggerBench
{
    private LoggerInterface $line;

    private LoggerInterface $json;

    private LoggerInterface $filtered;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'monolog' => ['name' => 'monolog'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $stream = fopen('/dev/null', 'a');

        if ($stream === false) {
            throw new RuntimeException('Cannot open /dev/null for the log benchmarks.');
        }

        if ($params['name'] === 'psr-components') {
            $this->line = new Logger($stream);
            $this->json = new Logger($stream, format: Format::Json);
            $this->filtered = new Logger($stream, LogLevel::Warning);

            return;
        }

        if ($params['name'] !== 'monolog') {
            throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\".");
        }

        $this->line = self::monolog($stream, Level::Debug, new LineFormatter());
        $this->json = self::monolog($stream, Level::Debug, new JsonFormatter());
        $this->filtered = self::monolog($stream, Level::Warning, new LineFormatter());
    }

    public function benchLine(): void
    {
        $this->line->warning('Retrying in {delay}s', ['delay' => 2]);
    }

    public function benchJson(): void
    {
        $this->json->warning('Retrying in {delay}s', ['delay' => 2]);
    }

    public function benchFiltered(): void
    {
        $this->filtered->debug('Retrying in {delay}s', ['delay' => 2]);
    }

    /** @param resource $stream */
    private static function monolog($stream, Level $level, FormatterInterface $formatter): MonologLogger
    {
        $handler = new StreamHandler($stream, $level);
        $handler->setFormatter($formatter);

        return new MonologLogger('bench', [$handler], [new PsrLogMessageProcessor()]);
    }
}
