<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Internal;

use NoDiscard;
use Override;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Message\Exceptions\InvalidProtocolVersion;
use PsrComponents\Http\Message\Stream;

trait Message
{
    #[Override]
    public function getProtocolVersion(): string
    {
        return $this->protocol;
    }

    #[Override]
    #[NoDiscard]
    public function withProtocolVersion(string $version): static
    {
        return clone($this, ['protocol' => self::protocol($version)]);
    }

    /** @return array<string, list<string>> */
    #[Override]
    public function getHeaders(): array
    {
        return $this->headers->all();
    }

    #[Override]
    public function hasHeader(string $name): bool
    {
        return $this->headers->has($name);
    }

    /** @return list<string> */
    #[Override]
    public function getHeader(string $name): array
    {
        return $this->headers->get($name);
    }

    #[Override]
    public function getHeaderLine(string $name): string
    {
        return $this->headers->line($name);
    }

    #[Override]
    #[NoDiscard]
    public function withHeader(string $name, mixed $value): static
    {
        return clone($this, ['headers' => $this->headers->with($name, $value)]);
    }

    #[Override]
    #[NoDiscard]
    public function withAddedHeader(string $name, mixed $value): static
    {
        return clone($this, ['headers' => $this->headers->withAdded($name, $value)]);
    }

    #[Override]
    #[NoDiscard]
    public function withoutHeader(string $name): static
    {
        return clone($this, ['headers' => $this->headers->without($name)]);
    }

    #[Override]
    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    #[Override]
    #[NoDiscard]
    public function withBody(StreamInterface $body): static
    {
        return clone($this, ['body' => $body]);
    }

    private static function protocol(string $version): string
    {
        if (preg_match('/^\d(?:\.\d)?$/D', $version) !== 1) {
            throw new InvalidProtocolVersion($version);
        }

        return $version;
    }

    private static function body(StreamInterface|string $body): StreamInterface
    {
        return is_string($body) ? new Stream($body) : $body;
    }
}
