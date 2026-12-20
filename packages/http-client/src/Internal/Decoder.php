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

        if (inflate_get_status($this->context) !== ZLIB_STREAM_END) {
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
        foreach (str_split($bytes, self::SLICE) as $slice) {
            [$out, $warning] = Quietly::run(static fn(): string|false => inflate_add($context, $slice, ZLIB_SYNC_FLUSH));

            if ($out === false) {
                throw new Malformed('the response body could not be decompressed: ' . str_replace('inflate_add(): ', '', (string) $warning));
            }

            $sink($out);
        }
    }
}
