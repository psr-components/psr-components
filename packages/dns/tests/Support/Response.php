<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

use InvalidArgumentException;
use PsrComponents\Dns\Internal\Encoder;
use PsrComponents\Dns\Internal\Message;
use PsrComponents\Dns\Internal\Records;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Soa;
use PsrComponents\Dns\RecordInterface;

final class Response
{
    private int $rcode = 0;

    private bool $truncated = false;

    /** @var list<RecordInterface> */
    private array $answers = [];

    /** @var list<RecordInterface> */
    private array $authority = [];

    public function __construct(private int $id, private string $name, private int $type) {}

    public function a(string $address, int $ttl = 300): self
    {
        $this->answers[] = A::of($this->name, $address, $ttl);

        return $this;
    }

    public function aaaa(string $address, int $ttl = 300): self
    {
        $this->answers[] = Aaaa::of($this->name, $address, $ttl);

        return $this;
    }

    public function record(int $type, string $rdata, int $ttl = 300, ?string $name = null): self
    {
        $this->answers[] = Records::from($name ?? $this->name, $type, $ttl, $rdata);

        return $this;
    }

    public function soa(string $zone, int $ttl, int $minimum): self
    {
        $this->authority[] = Soa::of($zone, 'ns.example.net', 'hostmaster.example.net', minimum: $minimum, ttl: $ttl);

        return $this;
    }

    public function rcode(int $code): self
    {
        if ($code < 0 || $code > 15) {
            throw new InvalidArgumentException(sprintf('A response without an OPT record carries a response code from 0 to 15, not %d.', $code));
        }

        $this->rcode = $code;

        return $this;
    }

    public function truncated(): self
    {
        $this->truncated = true;

        return $this;
    }

    public function id(int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function question(string $name, ?int $type = null): self
    {
        $this->name = $name;
        $this->type = $type ?? $this->type;

        return $this;
    }

    public function bytes(): string
    {
        return Encoder::message(new Message($this->id, 0x8180 | ($this->truncated ? 0x0200 : 0) | $this->rcode, $this->rcode, $this->name, $this->type, $this->answers, $this->authority));
    }
}
