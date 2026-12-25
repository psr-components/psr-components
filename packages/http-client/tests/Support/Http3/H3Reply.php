<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

final readonly class H3Reply
{
    /**
     * @param array<string, string> $headers
     * @param list<array{int, string, bool}> $unis
     * @param list<array{string, string, int}> $pieces
     */
    private function __construct(
        private string $kind,
        private int $status = 0,
        private array $headers = [],
        private string $bytes = '',
        private bool $fin = true,
        private int $code = 0,
        private bool $early = false,
        private ?int $goaway = null,
        private ?int $close = null,
        private string $control = '',
        private array $unis = [],
        private int $delay = 0,
        private ?int $stopAfter = null,
        private bool $endControl = false,
        private int $closeAfter = 0,
        private ?int $stopControl = null,
        private array $pieces = [],
        private ?string $forget = null,
        private ?H3Reply $later = null,
        private int $laterAfter = 0,
    ) {}

    /** @param array<string, string> $headers */
    public static function response(int $status, array $headers = [], string $body = ''): self
    {
        return new self('response', $status, $headers, $body);
    }

    public static function raw(string $bytes, bool $fin = true): self
    {
        return new self('raw', bytes: $bytes, fin: $fin);
    }

    public static function reset(int $code): self
    {
        return new self('reset', code: $code);
    }

    public static function stop(int $code): self
    {
        return new self('stop', code: $code);
    }

    public static function echo(): self
    {
        return new self('echo');
    }

    public static function silent(): self
    {
        return new self('silent');
    }

    public function early(): self
    {
        return $this->with(['early' => true]);
    }

    public function thenGoaway(int $id): self
    {
        return $this->with(['goaway' => $id]);
    }

    public function thenStop(int $code): self
    {
        return $this->with(['stopAfter' => $code]);
    }

    public function thenClose(int $code, int $afterMicros = 0): self
    {
        return $this->with(['close' => $code, 'closeAfter' => $afterMicros]);
    }

    public function thenLater(H3Reply $reply, int $afterMicros): self
    {
        return $this->with(['later' => $reply, 'laterAfter' => $afterMicros]);
    }

    public function thenForgetOnceAcked(): self
    {
        return $this->with(['forget' => 'acked']);
    }

    public function thenFallSilentOnceAcked(): self
    {
        return $this->with(['forget' => 'silent']);
    }

    public function thenForgetAtNextRequest(): self
    {
        return $this->with(['forget' => 'next']);
    }

    public function thenForgetNow(): self
    {
        return $this->with(['forget' => 'now']);
    }

    public function control(string $bytes): self
    {
        return $this->with(['control' => $this->control . $bytes]);
    }

    public function stopControl(int $code): self
    {
        return $this->with(['stopControl' => $code]);
    }

    public function endControl(): self
    {
        return $this->with(['endControl' => true]);
    }

    public function uni(int $type, string $bytes, bool $fin = false): self
    {
        return $this->with(['unis' => [...$this->unis, [$type, $bytes, $fin]]]);
    }

    public function uniInPieces(string $head, string $tail, int $afterMicros): self
    {
        return $this->with(['pieces' => [...$this->pieces, [$head, $tail, $afterMicros]]]);
    }

    public function delayed(int $micros): self
    {
        return $this->with(['delay' => $micros]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'status' => $this->status,
            'headers' => array_map(static fn(string $name, string $value): array => [base64_encode($name), base64_encode($value)], array_keys($this->headers), array_values($this->headers)),
            'bytes' => base64_encode($this->bytes),
            'fin' => $this->fin,
            'code' => $this->code,
            'early' => $this->early,
            'goaway' => $this->goaway,
            'close' => $this->close,
            'control' => base64_encode($this->control),
            'unis' => array_map(static fn(array $uni): array => [$uni[0], base64_encode($uni[1]), $uni[2]], $this->unis),
            'delay' => $this->delay,
            'stopAfter' => $this->stopAfter,
            'endControl' => $this->endControl,
            'closeAfter' => $this->closeAfter,
            'stopControl' => $this->stopControl,
            'pieces' => array_map(static fn(array $piece): array => [base64_encode($piece[0]), base64_encode($piece[1]), $piece[2]], $this->pieces),
            'forget' => $this->forget,
            'later' => $this->later?->toArray(),
            'laterAfter' => $this->laterAfter,
        ];
    }

    /** @param array<string, mixed> $changes */
    private function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
