<?php

declare(strict_types=1);

namespace PsrComponents\Log;

use Override;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Log\Exceptions\InvalidStream;
use PsrComponents\Log\Exceptions\StreamNotOpened;
use PsrComponents\Log\Internal\Escaper;
use PsrComponents\Log\Internal\Interpolator;
use PsrComponents\Log\Internal\LevelMethods;
use PsrComponents\Log\Internal\Normalizer;
use Stringable;
use ValueError;

final class Logger implements LoggerInterface
{
    use LevelMethods;

    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var resource|closed-resource */
    private $stream;

    private readonly ?string $path;

    private readonly int $threshold;

    public function __construct(
        mixed $stream = 'php://stderr',
        LogLevel|string $level = LogLevel::Debug,
        private readonly Format $format = Format::Line,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
        $this->threshold = LogLevel::parse($level)->severity();

        if (is_string($stream)) {
            $this->stream = self::open($stream);
            $this->path = $stream;

            return;
        }

        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidStream(get_debug_type($stream));
        }

        $meta = stream_get_meta_data($stream);

        if (strpbrk($meta['mode'], 'waxc+') === false) {
            throw new StreamNotOpened($meta['uri'] ?? 'stream', 'it is open for reading only; open it with mode "a" or "w", or pass a path');
        }

        $this->stream = $stream;
        $this->path = null;
    }

    public function __clone()
    {
        if ($this->path !== null) {
            $this->stream = self::open($this->path);
        }
    }

    public function __destruct()
    {
        if ($this->path !== null && is_resource($this->stream)) {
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
            $record = Escaper::unicode(json_encode([
                'time' => $time,
                'level' => $level->value,
                'message' => $text,
                'context' => Normalizer::context($context),
            ], self::JSON));
        } else {
            $record = $time . ' ' . strtoupper($level->value) . ' ' . Escaper::line($text)
                . ($context === [] ? '' : ' ' . Escaper::line(json_encode(Normalizer::context($context), self::JSON)));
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
            throw new StreamNotOpened($path, 'the path is empty; pass a file path or an open stream');
        }

        $error = null;
        $hint = '; check that the directory exists and that PHP can write to it';
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error ??= $message;

            return true;
        });

        try {
            $stream = fopen($path, 'a');
        } catch (ValueError $exception) {
            $error ??= $exception->getMessage();
            $hint = '';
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

            throw new StreamNotOpened($path, rtrim($error, '.') . $hint);
        }

        return $stream;
    }
}
