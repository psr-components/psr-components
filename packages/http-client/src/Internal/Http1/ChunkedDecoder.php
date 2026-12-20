<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http1;

/**
 * @internal
 */
final class ChunkedDecoder
{
    public const int MAX_SIZE_LINE = 1_024;

    public const int MAX_TRAILERS = 65_536;

    private const int SIZE = 0;

    private const int DATA = 1;

    private const int DATA_END = 2;

    private const int TRAILER = 3;

    private const int DONE = 4;

    private int $state = self::SIZE;

    private string $buffer = '';

    private int $remaining = 0;

    private int $trailers = 0;

    public function feed(string $bytes): string
    {
        if ($this->state === self::DONE) {
            $this->buffer .= $bytes;

            return '';
        }

        $this->buffer .= $bytes;
        $out = '';

        while (true) {
            switch ($this->state) {
                case self::SIZE:
                    $line = $this->line(self::MAX_SIZE_LINE, 'a chunk-size line is longer than 1024 bytes', 'a chunk-size line ends with a bare LF');

                    if ($line === null) {
                        return $out;
                    }

                    $size = trim(explode(';', $line, 2)[0], " \t");

                    if (preg_match('/^[0-9A-Fa-f]{1,15}$/D', $size) !== 1) {
                        throw new Malformed(sprintf('the chunk size "%s" is not hexadecimal', $size));
                    }

                    $this->remaining = (int) hexdec($size);
                    $this->state = $this->remaining === 0 ? self::TRAILER : self::DATA;

                    break;

                case self::DATA:
                    if ($this->buffer === '') {
                        return $out;
                    }

                    $take = substr($this->buffer, 0, $this->remaining);
                    $out .= $take;
                    $this->remaining -= strlen($take);
                    $this->buffer = substr($this->buffer, strlen($take));

                    if ($this->remaining === 0) {
                        $this->state = self::DATA_END;
                    }

                    break;

                case self::DATA_END:
                    if (strlen($this->buffer) < 2) {
                        if ($this->buffer !== '' && $this->buffer !== "\r") {
                            throw new Malformed('a chunk is not followed by CRLF');
                        }

                        return $out;
                    }

                    if (!str_starts_with($this->buffer, "\r\n")) {
                        throw new Malformed('a chunk is not followed by CRLF');
                    }

                    $this->buffer = substr($this->buffer, 2);
                    $this->state = self::SIZE;

                    break;

                default:
                    $line = $this->line(self::MAX_TRAILERS - $this->trailers, 'the trailer section is larger than 65536 bytes', 'a trailer line ends with a bare LF');

                    if ($line === null) {
                        return $out;
                    }

                    $this->trailers += strlen($line) + 2;

                    if ($line === '') {
                        $this->state = self::DONE;

                        return $out;
                    }
            }
        }
    }

    public function done(): bool
    {
        return $this->state === self::DONE;
    }

    public function rest(): string
    {
        return $this->state === self::DONE ? $this->buffer : '';
    }

    private function line(int $limit, string $tooLong, string $bareLf): ?string
    {
        $end = strpos($this->buffer, "\n");

        if ($end === false) {
            if (strlen($this->buffer) > $limit) {
                throw new Malformed($tooLong);
            }

            return null;
        }

        if ($end > $limit) {
            throw new Malformed($tooLong);
        }

        if ($end === 0 || $this->buffer[$end - 1] !== "\r") {
            throw new Malformed($bareLf);
        }

        $line = substr($this->buffer, 0, $end - 1);
        $this->buffer = substr($this->buffer, $end + 1);

        return $line;
    }
}
