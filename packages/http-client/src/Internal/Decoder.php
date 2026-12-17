<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use InflateContext;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Io\Quietly;

final class Decoder
{
    private ?InflateContext $context = null;

    private string $pending = '';

    private function __construct(private readonly bool $gzip) {}

    public static function for(string $coding): ?self
    {
        return match (strtolower(trim($coding))) {
            'gzip', 'x-gzip' => new self(true),
            'deflate' => new self(false),
            default => null,
        };
    }

    public function push(string $bytes): string
    {
        if (!$this->context instanceof InflateContext) {
            $this->pending .= $bytes;

            if (!$this->gzip && strlen($this->pending) < 2) {
                return '';
            }

            $bytes = $this->pending;
            $this->pending = '';
            $this->context = $this->start($bytes);
        }

        return $this->inflate($this->context, $bytes, ZLIB_SYNC_FLUSH);
    }

    public function finish(): string
    {
        $out = '';

        if (!$this->context instanceof InflateContext) {
            $this->context = $this->start($this->pending);
            $out = $this->inflate($this->context, $this->pending, ZLIB_SYNC_FLUSH);
            $this->pending = '';
        }

        if (inflate_get_status($this->context) !== ZLIB_STREAM_END) {
            throw new Malformed('the response body could not be decompressed: it ended before the compressed stream did');
        }

        return $out;
    }

    private function start(string $head): InflateContext
    {
        $wrapped = strlen($head) >= 2 && (ord($head[0]) & 0x0F) === 8 && ((ord($head[0]) << 8) | ord($head[1])) % 31 === 0;
        $context = inflate_init($this->gzip ? ZLIB_ENCODING_GZIP : ($wrapped ? ZLIB_ENCODING_DEFLATE : ZLIB_ENCODING_RAW));

        assert($context instanceof InflateContext);

        return $context;
    }

    private function inflate(InflateContext $context, string $bytes, int $flush): string
    {
        [$out, $warning] = Quietly::run(static fn(): string|false => inflate_add($context, $bytes, $flush));

        if ($out === false) {
            throw new Malformed('the response body could not be decompressed: ' . str_replace('inflate_add(): ', '', (string) $warning));
        }

        return $out;
    }
}
