<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Internal;

use Error;
use NoDiscard;
use Override;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Message\Exceptions\InvalidProtocolVersion;
use PsrComponents\Http\Message\Stream;

/**
 * @internal
 */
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
        $new = clone $this;
        $new->protocol = self::protocol($version);

        return $new;
    }

    /** @return array<string, list<string>> */
    #[Override]
    public function getHeaders(): array
    {
        return $this->headers;
    }

    #[Override]
    public function hasHeader(string $name): bool
    {
        return isset($this->headerNames[strtolower($name)]);
    }

    /** @return list<string> */
    #[Override]
    public function getHeader(string $name): array
    {
        $existing = $this->headerNames[strtolower($name)] ?? null;

        return $existing === null ? [] : $this->headers[$existing];
    }

    #[Override]
    public function getHeaderLine(string $name): string
    {
        $existing = $this->headerNames[strtolower($name)] ?? null;

        return $existing === null ? '' : implode(', ', $this->headers[$existing]);
    }

    #[Override]
    #[NoDiscard]
    public function withHeader(string $name, mixed $value): static
    {
        $list = Headers::values($name, $value);
        $lower = strtolower($name);
        $new = clone $this;

        if (isset($new->headerNames[$lower])) {
            unset($new->headers[$new->headerNames[$lower]]);
        }

        $new->headerNames[$lower] = $name;
        $new->headers[$name] = $list;

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withAddedHeader(string $name, mixed $value): static
    {
        $list = Headers::values($name, $value);
        $lower = strtolower($name);
        $existing = $this->headerNames[$lower] ?? null;

        $headers = $this->headers;

        if ($existing !== null) {
            $headers[$existing] = array_merge($headers[$existing], $list);

            $new = clone $this;
            $new->headers = $headers;

            return $new;
        }

        $names = $this->headerNames;
        $headers[$name] = $list;
        $names[$lower] = $name;

        $new = clone $this;
        $new->headers = $headers;
        $new->headerNames = $names;

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withoutHeader(string $name): static
    {
        $lower = strtolower($name);
        $existing = $this->headerNames[$lower] ?? null;

        if ($existing === null) {
            return clone $this;
        }

        $headers = $this->headers;
        $names = $this->headerNames;
        unset($headers[$existing], $names[$lower]);

        $new = clone $this;
        $new->headers = $headers;
        $new->headerNames = $names;

        return $new;
    }

    #[Override]
    public function getBody(): StreamInterface
    {
        return $this->body ??= new Stream('');
    }

    #[Override]
    #[NoDiscard]
    public function withBody(StreamInterface $body): static
    {
        $new = clone $this;
        $new->body = $body;

        return $new;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function restoreMessage(array $data): void
    {
        $headers = $data['headers'] ?? null;
        $body = $data['body'] ?? null;
        $protocol = $data['protocol'] ?? null;

        if (!is_array($headers) || !is_string($protocol) || ($body !== null && !$body instanceof StreamInterface)) {
            throw self::invalidSerialization();
        }

        [$this->headers, $this->headerNames] = Headers::parse($headers);
        $this->body = $body;
        $this->protocol = self::protocol($protocol);
    }

    private static function invalidSerialization(): Error
    {
        return new Error(sprintf('Invalid serialization data for %s object', self::class));
    }

    private static function protocol(string $version): string
    {
        if ($version !== '1.1' && preg_match('/^\d(?:\.\d)?$/D', $version) !== 1) {
            throw new InvalidProtocolVersion($version);
        }

        return $version;
    }

}
