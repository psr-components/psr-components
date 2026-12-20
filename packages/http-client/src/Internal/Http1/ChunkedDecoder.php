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

    private const string HEX = '0123456789ABCDEFabcdef';

    private const string EXTENSIONS = '/^(?:[ \t]*+;[ \t]*+[!#$%&\'*+\-.^_`|~0-9A-Za-z]++(?:[ \t]*+=[ \t]*+(?:[!#$%&\'*+\-.^_`|~0-9A-Za-z]++|"(?:[\t \x21\x23-\x5B\x5D-\x7E\x80-\xFF]|\\\\[\t \x21-\x7E\x80-\xFF])*+"))?+)*+$/D';

    private int $state = self::SIZE;

    private string $buffer = '';

    private int $at = 0;

    private int $remaining = 0;

    private int $trailers = 0;

    public function feed(string $bytes): string
    {
        $this->buffer .= $bytes;

        if ($this->state === self::DONE) {
            return '';
        }

        $out = '';

        while (true) {
            switch ($this->state) {
                case self::SIZE:
                    $line = $this->line(self::MAX_SIZE_LINE, 'a chunk-size line is longer than 1024 bytes', 'a chunk-size line ends with a bare LF');

                    if ($line === null) {
                        return $this->consumed($out);
                    }

                    $digits = strspn($line, self::HEX);

                    if ($digits === 0 || $digits > 15) {
                        throw new Malformed(sprintf('the chunk size "%s" is not hexadecimal', addcslashes(explode(';', $line, 2)[0], "\0..\37\177")));
                    }

                    if (preg_match(self::EXTENSIONS, substr($line, $digits)) !== 1) {
                        throw new Malformed(sprintf('the chunk-size line "%s" has a malformed chunk extension', addcslashes($line, "\0..\37\177")));
                    }

                    $this->remaining = (int) hexdec(substr($line, 0, $digits));
                    $this->state = $this->remaining === 0 ? self::TRAILER : self::DATA;

                    break;

                case self::DATA:
                    $take = min($this->remaining, strlen($this->buffer) - $this->at);

                    if ($take === 0) {
                        return $this->consumed($out);
                    }

                    $out .= substr($this->buffer, $this->at, $take);
                    $this->at += $take;
                    $this->remaining -= $take;

                    if ($this->remaining === 0) {
                        $this->state = self::DATA_END;
                    }

                    break;

                case self::DATA_END:
                    $left = strlen($this->buffer) - $this->at;

                    if ($left < 2) {
                        if ($left === 1 && $this->buffer[$this->at] !== "\r") {
                            throw new Malformed('a chunk is not followed by CRLF');
                        }

                        return $this->consumed($out);
                    }

                    if ($this->buffer[$this->at] !== "\r" || $this->buffer[$this->at + 1] !== "\n") {
                        throw new Malformed('a chunk is not followed by CRLF');
                    }

                    $this->at += 2;
                    $this->state = self::SIZE;

                    break;

                default:
                    $line = $this->line(self::MAX_TRAILERS - $this->trailers, 'the trailer section is larger than 65536 bytes', 'a trailer line ends with a bare LF');

                    if ($line === null) {
                        return $this->consumed($out);
                    }

                    $this->trailers += strlen($line) + 2;

                    if ($line === '') {
                        $this->state = self::DONE;

                        return $this->consumed($out);
                    }

                    ResponseParser::field($line, 'trailer');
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

    private function consumed(string $out): string
    {
        $this->buffer = substr($this->buffer, $this->at);
        $this->at = 0;

        return $out;
    }

    private function line(int $limit, string $tooLong, string $bareLf): ?string
    {
        $end = strpos($this->buffer, "\n", $this->at);

        if ($end === false) {
            if (strlen($this->buffer) - $this->at > $limit) {
                throw new Malformed($tooLong);
            }

            return null;
        }

        if ($end - $this->at > $limit) {
            throw new Malformed($tooLong);
        }

        if ($end === $this->at || $this->buffer[$end - 1] !== "\r") {
            throw new Malformed($bareLf);
        }

        $line = substr($this->buffer, $this->at, $end - 1 - $this->at);
        $this->at = $end + 1;

        return $line;
    }
}
