<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Closure;
use InflateContext;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Io\Quietly;

/**
 * @internal
 */
final class Decoder
{
    public const int SLICE = 4096;

    private ?InflateContext $context = null;

    private string $pending = '';

    private bool $received = false;

    private int $fed = 0;

    private bool $ended = false;

    private string $tail = '';

    private function __construct(private readonly bool $gzip) {}

    public static function for(string $coding): ?self
    {
        return match (strtolower(trim($coding))) {
            'gzip', 'x-gzip' => new self(true),
            'deflate' => new self(false),
            default => null,
        };
    }

    /** @param Closure(string): void $sink */
    public function push(string $bytes, Closure $sink): void
    {
        $this->received = $this->received || $bytes !== '';

        if (!$this->context instanceof InflateContext) {
            $this->pending .= $bytes;

            if (!$this->gzip && strlen($this->pending) < 2) {
                return;
            }

            $bytes = $this->pending;
            $this->pending = '';
            $this->context = $this->start($bytes);
        }

        $this->inflate($this->context, $bytes, $sink);
    }

    /** @param Closure(string): void $sink */
    public function finish(Closure $sink): void
    {
        if (!$this->received) {
            return;
        }

        if (!$this->context instanceof InflateContext) {
            $this->context = $this->start($this->pending);
            $this->inflate($this->context, $this->pending, $sink);
            $this->pending = '';
        }

        if ($this->tail !== '') {
            throw self::trailing();
        }

        if (!$this->ended) {
            throw new Malformed('the response body could not be decompressed: it ended before the compressed stream did');
        }
    }

    private function start(string $head): InflateContext
    {
        $wrapped = strlen($head) >= 2 && (ord($head[0]) & 0x0F) === 8 && ((ord($head[0]) << 8) | ord($head[1])) % 31 === 0;
        $context = inflate_init($this->gzip ? ZLIB_ENCODING_GZIP : ($wrapped ? ZLIB_ENCODING_DEFLATE : ZLIB_ENCODING_RAW));

        return $context instanceof InflateContext ? $context : throw new Malformed('the response body could not be decompressed: zlib could not start');
    }

    /** @param Closure(string): void $sink */
    private function inflate(InflateContext $context, string $bytes, Closure $sink): void
    {
        $at = 0;
        $length = strlen($bytes);

        while ($at < $length) {
            if ($this->ended) {
                $this->tail .= substr($bytes, $at);

                if (!$this->gzip || (strlen($this->tail) >= 2 && !str_starts_with($this->tail, "\x1f\x8b"))) {
                    throw self::trailing();
                }

                if (strlen($this->tail) < 2) {
                    return;
                }

                $context = $this->start($this->tail);
                $this->context = $context;
                $bytes = $this->tail;
                $length = strlen($bytes);
                $at = 0;
                $this->tail = '';
                $this->fed = 0;
                $this->ended = false;
            }

            $slice = substr($bytes, $at, self::SLICE);
            [$out, $warning] = Quietly::run(static fn(): string|false => inflate_add($context, $slice, ZLIB_SYNC_FLUSH));

            if ($out === false) {
                throw new Malformed('the response body could not be decompressed: ' . str_replace('inflate_add(): ', '', (string) $warning));
            }

            $sink($out);

            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                $at += inflate_get_read_len($context) - $this->fed;
                $this->ended = true;

                continue;
            }

            $this->fed += strlen($slice);
            $at += strlen($slice);
        }
    }

    private static function trailing(): Malformed
    {
        return new Malformed('the response body could not be decompressed: it has data after the end of the compressed stream');
    }
}
