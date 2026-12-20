<?php

declare(strict_types=1);

namespace PsrComponents\Link;

use ArrayIterator;
use Countable;
use Error;
use Iterator;
use IteratorAggregate;
use NoDiscard;
use Override;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\UriInterface;
use Psr\Link\EvolvableLinkProviderInterface;
use Psr\Link\LinkInterface;
use PsrComponents\Link\Internal\Normal;
use PsrComponents\Link\Internal\Parser;
use PsrComponents\Link\Internal\Resolver;
use PsrComponents\Link\Internal\Rules;
use PsrComponents\Link\Internal\Writer;
use Stringable;

/**
 * @implements IteratorAggregate<int, LinkInterface>
 */
final class Links implements EvolvableLinkProviderInterface, IteratorAggregate, Countable, Stringable
{
    /** @var list<LinkInterface> */
    private array $links;

    public function __construct(LinkInterface ...$links)
    {
        if (isset($this->links)) {
            throw new Error(\sprintf('Cannot modify readonly property %s::$links', self::class));
        }

        $this->links = array_values($links);
    }

    /**
     * @param string|list<string>|MessageInterface $header
     */
    public static function from(string|array|MessageInterface $header, string|UriInterface|null $base = null): self
    {
        if ($header instanceof MessageInterface) {
            $header = $header->getHeader('Link');
        }

        $base = $base === null ? null : Resolver::base((string) $base);
        $links = new self();

        if (\is_string($header)) {
            $links->links = Parser::parse($header, $base);

            return $links;
        }

        foreach ($header as $line) {
            array_push($links->links, ...Parser::parse($line, $base));
        }

        return $links;
    }

    /**
     * @return array{links: list<LinkInterface>}
     */
    public function __serialize(): array
    {
        return ['links' => $this->links];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $links = $data['links'] ?? null;

        if (!\is_array($links)) {
            throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
        }

        $this->links = [];

        foreach ($links as $link) {
            if (!$link instanceof LinkInterface) {
                throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
            }

            $this->links[] = $link;
        }
    }

    /** @return list<LinkInterface> */
    #[Override]
    public function getLinks(): array
    {
        return $this->links;
    }

    /** @return list<LinkInterface> */
    #[Override]
    public function getLinksByRel(string $rel): array
    {
        $rel = Rules::canonical($rel);

        return array_values(array_filter($this->links, static fn(LinkInterface $link): bool => self::has($link, $rel)));
    }

    #[Override]
    #[NoDiscard]
    public function withLink(LinkInterface $link): static
    {
        if (\in_array($link, $this->links, true)) {
            return $this;
        }

        $new = clone $this;
        $new->links[] = $link;

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withoutLink(LinkInterface $link): static
    {
        $key = Normal::of($link);
        $kept = array_values(array_filter($this->links, static fn(LinkInterface $one): bool => $one !== $link && Normal::of($one) !== $key));

        if (\count($kept) === \count($this->links)) {
            return $this;
        }

        $new = clone $this;
        $new->links = $kept;

        return $new;
    }

    public function first(string $rel): ?LinkInterface
    {
        $rel = Rules::canonical($rel);

        foreach ($this->links as $link) {
            if (self::has($link, $rel)) {
                return $link;
            }
        }

        return null;
    }

    public function href(string $rel): ?string
    {
        return $this->first($rel)?->getHref();
    }

    /**
     * @template T of MessageInterface
     *
     * @param T $message
     *
     * @return T
     */
    #[NoDiscard]
    public function addTo(MessageInterface $message): MessageInterface
    {
        return $this->links === [] ? $message : $message->withAddedHeader('Link', Writer::write($this->links));
    }

    #[Override]
    public function __toString(): string
    {
        return Writer::write($this->links);
    }

    /** @return Iterator<int, LinkInterface> */
    #[Override]
    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->links);
    }

    #[Override]
    public function count(): int
    {
        return \count($this->links);
    }

    private static function has(LinkInterface $link, string $rel): bool
    {
        if ($link instanceof Link) {
            return \in_array($rel, $link->getRels(), true);
        }
        return array_any($link->getRels(), fn(string $one): bool => Rules::canonical($one) === $rel);
    }
}
