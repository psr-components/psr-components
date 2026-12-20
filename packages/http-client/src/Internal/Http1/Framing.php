<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http1;

/**
 * @internal
 */
final readonly class Framing
{
    private function __construct(public FramingKind $kind, public int $length = 0) {}

    public static function none(): self
    {
        return new self(FramingKind::None);
    }

    public static function length(int $length): self
    {
        return new self(FramingKind::Length, $length);
    }

    public static function chunked(): self
    {
        return new self(FramingKind::Chunked);
    }

    public static function untilClose(): self
    {
        return new self(FramingKind::UntilClose);
    }

    public static function forResponse(ResponseHead $head, string $method): self
    {
        if (strtoupper($method) === 'HEAD' || $head->status < 200 || $head->status === 204 || $head->status === 304) {
            return self::none();
        }

        $codings = $head->header('Transfer-Encoding');
        $lengths = $head->header('Content-Length');

        if ($codings !== []) {
            if ($lengths !== []) {
                throw new Malformed('the response sets both Transfer-Encoding and Content-Length');
            }

            $line = implode(', ', $codings);

            if (array_map(static fn(string $coding): string => strtolower(trim($coding)), explode(',', $line)) !== ['chunked']) {
                throw new Malformed(sprintf('the transfer coding "%s" is not supported; only chunked is', $line));
            }

            return self::chunked();
        }

        if ($lengths === []) {
            return self::untilClose();
        }

        $values = array_map(trim(...), explode(',', implode(',', $lengths)));

        foreach ($values as $value) {
            if (preg_match('/^\d{1,18}$/D', $value) !== 1) {
                throw new Malformed(sprintf('the Content-Length "%s" is not a number of bytes', $value));
            }
        }

        if (count(array_unique($values)) > 1) {
            throw new Malformed('the response has conflicting Content-Length values');
        }

        return self::length((int) $values[0]);
    }
}
