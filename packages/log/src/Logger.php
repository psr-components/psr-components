<?php

declare(strict_types=1);

namespace PsrComponents\Log;

use Override;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Log\Exceptions\StreamNotOpened;
use PsrComponents\Log\Internal\Interpolator;
use PsrComponents\Log\Internal\LevelMethods;
use PsrComponents\Log\Internal\Normalizer;
use stdClass;
use Stringable;
use ValueError;

final class Logger implements LoggerInterface
{
    use LevelMethods;

    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var resource|closed-resource */
    private $stream;

    private readonly bool $owned;

    private readonly int $threshold;

    public function __construct(
        mixed $stream = 'php://stderr',
        LogLevel $level = LogLevel::Debug,
        private readonly Format $format = Format::Line,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
        $this->threshold = $level->severity();

        if (is_string($stream)) {
            $this->stream = self::open($stream);
            $this->owned = true;

            return;
        }

        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new StreamNotOpened(get_debug_type($stream), 'it is not an open stream resource; pass an open stream or a path');
        }

        $this->stream = $stream;
        $this->owned = false;
    }

    public function __destruct()
    {
        if ($this->owned && is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $level = LogLevel::parse($level);

        if ($level->severity() > $this->threshold || !is_resource($this->stream)) {
            return;
        }

        $time = $this->clock->now()->format('Y-m-d\TH:i:s.uP');
        $text = Interpolator::interpolate((string) $message, $context);

        if ($this->format === Format::Json) {
            $record = self::escapeUnicode(json_encode([
                'time' => $time,
                'level' => $level->value,
                'message' => $text,
                'context' => $context === [] ? new stdClass() : Normalizer::normalize($context),
            ], self::JSON));
        } else {
            $record = $time . ' ' . strtoupper($level->value) . ' ' . self::escape($text)
                . ($context === [] ? '' : ' ' . self::escape(json_encode(Normalizer::normalize($context), self::JSON)));
        }

        set_error_handler(static fn(): bool => true);

        try {
            fwrite($this->stream, $record . "\n");
        } finally {
            restore_error_handler();
        }
    }

    /** @return resource */
    private static function open(string $path)
    {
        if ($path === '') {
            throw new StreamNotOpened($path, 'the path is empty');
        }

        $error = null;
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error ??= $message;

            return true;
        });

        try {
            $stream = fopen($path, 'a');
        } catch (ValueError $exception) {
            $error ??= $exception->getMessage();
            $stream = false;
        } finally {
            restore_error_handler();
        }

        if ($stream === false) {
            $error ??= 'fopen() failed';

            foreach (['fopen(): ', "fopen({$path}): ", 'Failed to open stream: '] as $prefix) {
                if (str_starts_with($error, $prefix)) {
                    $error = substr($error, strlen($prefix));
                }
            }

            throw new StreamNotOpened($path, $error);
        }

        return $stream;
    }

    private static function escape(string $text): string
    {
        return self::escapeUnicode(preg_replace_callback(
            '/[\x00-\x1f\x7f]/',
            static fn(array $match): string => match ($match[0]) {
                "\n" => '\n',
                "\r" => '\r',
                "\t" => '\t',
                default => sprintf('\x%02x', ord($match[0])),
            },
            $text,
        ) ?? $text);
    }

    private static function escapeUnicode(string $text): string
    {
        return preg_replace_callback(
            '/\xc2[\x80-\x9f]|\xe2\x80[\xa8-\xae]|\xe2\x81[\xa6-\xa9]/',
            static fn(array $match): string => sprintf('\u%04x', strlen($match[0]) === 2
                ? ord($match[0][1])
                : 0x2000 | ((ord($match[0][1]) & 0x3f) << 6) | (ord($match[0][2]) & 0x3f)),
            $text,
        ) ?? $text;
    }
}
