<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

final readonly class Reply
{
    private function __construct(
        private string $kind,
        private string $bytes = '',
        private int $bytesPerWrite = 0,
        private int $microsBetween = 0,
        private bool $close = false,
        private bool $continue = false,
        private int $delay = 0,
        private int $afterData = -1,
    ) {}

    public static function with(string $bytes): self
    {
        return new self('with', $bytes);
    }

    public static function afterHead(string $bytes): self
    {
        return new self('afterHead', $bytes);
    }

    public static function h2(string $bytes): self
    {
        return new self('h2', $bytes);
    }

    public static function silent(): self
    {
        return new self('silent');
    }

    public static function closeAfterReading(): self
    {
        return new self('closeAfterReading');
    }

    public static function noHandshake(): self
    {
        return new self('noHandshake');
    }

    public static function handshakeAfter(int $micros): self
    {
        return new self('handshakeAfter', delay: $micros);
    }

    public function slowly(int $bytesPerWrite, int $microsBetween = 0): self
    {
        return new self($this->kind, $this->bytes, $bytesPerWrite, $microsBetween, $this->close, $this->continue, $this->delay, $this->afterData);
    }

    public function thenClose(): self
    {
        return new self($this->kind, $this->bytes, $this->bytesPerWrite, $this->microsBetween, true, $this->continue, $this->delay, $this->afterData);
    }

    public function continueFirst(): self
    {
        return new self($this->kind, $this->bytes, $this->bytesPerWrite, $this->microsBetween, $this->close, true, $this->delay);
    }

    public function delayed(int $micros): self
    {
        return new self($this->kind, $this->bytes, $this->bytesPerWrite, $this->microsBetween, $this->close, $this->continue, $micros, $this->afterData);
    }

    public function afterData(int $bytes): self
    {
        return new self($this->kind, $this->bytes, $this->bytesPerWrite, $this->microsBetween, $this->close, $this->continue, $this->delay, $bytes);
    }

    /** @return array<string, bool|int|string> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'bytes' => base64_encode($this->bytes),
            'bytesPerWrite' => $this->bytesPerWrite,
            'microsBetween' => $this->microsBetween,
            'close' => $this->close,
            'continue' => $this->continue,
            'delay' => $this->delay,
            'afterData' => $this->afterData,
        ];
    }
}
