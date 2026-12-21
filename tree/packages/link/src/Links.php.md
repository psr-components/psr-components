[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [link](../README.md) / [src](README.md) / `Links.php`

# `packages/link/src/Links.php`

**100.0%** of lines covered: 50 of 50.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/link/src/Links.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Link;
      6
      7         use ArrayIterator;
      8         use Countable;
      9         use Error;
     10         use Iterator;
     11         use IteratorAggregate;
     12         use NoDiscard;
     13         use Override;
     14         use Psr\Http\Message\MessageInterface;
     15         use Psr\Http\Message\UriInterface;
     16         use Psr\Link\EvolvableLinkProviderInterface;
     17         use Psr\Link\LinkInterface;
     18         use PsrComponents\Link\Internal\Normal;
     19         use PsrComponents\Link\Internal\Parser;
     20         use PsrComponents\Link\Internal\Resolver;
     21         use PsrComponents\Link\Internal\Rules;
     22         use PsrComponents\Link\Internal\Writer;
     23         use Stringable;
     24
     25         /**
     26          * @implements IteratorAggregate<int, LinkInterface>
     27          */
     28         final class Links implements EvolvableLinkProviderInterface, IteratorAggregate, Countable, Stringable
     29         {
     30             /** @var list<LinkInterface> */
     31             private array $links;
     32
+    33    88x      public function __construct(LinkInterface ...$links)
     34             {
+    35    88x          if (isset($this->links)) {
+    36     1x              throw new Error(\sprintf('Cannot modify readonly property %s::$links', self::class));
     37                 }
     38
+    39    88x          $this->links = array_values($links);
     40             }
     41
     42             /**
     43              * @param string|list<string>|MessageInterface $header
     44              */
+    45    61x      public static function from(string|array|MessageInterface $header, string|UriInterface|null $base = null): self
     46             {
+    47    61x          if ($header instanceof MessageInterface) {
+    48     8x              $header = $header->getHeader('Link');
     49                 }
     50
+    51    61x          $base = $base === null ? null : Resolver::base((string) $base);
+    52    58x          $links = new self();
     53
+    54    58x          if (\is_string($header)) {
+    55    56x              $links->links = Parser::parse($header, $base);
     56
+    57    56x              return $links;
     58                 }
     59
+    60     9x          foreach ($header as $line) {
+    61     9x              array_push($links->links, ...Parser::parse($line, $base));
     62                 }
     63
+    64     9x          return $links;
     65             }
     66
     67             /**
     68              * @return array{links: list<LinkInterface>}
     69              */
+    70     1x      public function __serialize(): array
     71             {
+    72     1x          return ['links' => $this->links];
     73             }
     74
     75             /**
     76              * @param array<array-key, mixed> $data
     77              */
+    78     1x      public function __unserialize(array $data): void
     79             {
+    80     1x          $links = $data['links'] ?? null;
     81
+    82     1x          if (!\is_array($links)) {
+    83     1x              throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
     84                 }
     85
+    86     1x          $this->links = [];
     87
+    88     1x          foreach ($links as $link) {
+    89     1x              if (!$link instanceof LinkInterface) {
+    90     1x                  throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
     91                     }
     92
+    93     1x              $this->links[] = $link;
     94                 }
     95             }
     96
     97             /** @return list<LinkInterface> */
     98             #[Override]
+    99    40x      public function getLinks(): array
    100             {
+   101    40x          return $this->links;
    102             }
    103
    104             /** @return list<LinkInterface> */
    105             #[Override]
+   106     2x      public function getLinksByRel(string $rel): array
    107             {
+   108     2x          $rel = Rules::canonical($rel);
    109
+   110     2x          return array_values(array_filter($this->links, static fn(LinkInterface $link): bool => self::has($link, $rel)));
    111             }
    112
    113             #[Override]
    114             #[NoDiscard]
+   115     4x      public function withLink(LinkInterface $link): static
    116             {
+   117     4x          if (\in_array($link, $this->links, true)) {
+   118     1x              return $this;
    119                 }
    120
+   121     4x          $new = clone $this;
+   122     4x          $new->links[] = $link;
    123
+   124     4x          return $new;
    125             }
    126
    127             #[Override]
    128             #[NoDiscard]
+   129     6x      public function withoutLink(LinkInterface $link): static
    130             {
+   131     6x          $key = Normal::of($link);
+   132     6x          $kept = array_values(array_filter($this->links, static fn(LinkInterface $one): bool => $one !== $link && Normal::of($one) !== $key));
    133
+   134     6x          if (\count($kept) === \count($this->links)) {
+   135     2x              return $this;
    136                 }
    137
+   138     5x          $new = clone $this;
+   139     5x          $new->links = $kept;
    140
+   141     5x          return $new;
    142             }
    143
+   144     8x      public function first(string $rel): ?LinkInterface
    145             {
+   146     8x          $rel = Rules::canonical($rel);
    147
+   148     8x          foreach ($this->links as $link) {
+   149     8x              if (self::has($link, $rel)) {
+   150     8x                  return $link;
    151                     }
    152                 }
    153
+   154     2x          return null;
    155             }
    156
+   157     7x      public function href(string $rel): ?string
    158             {
+   159     7x          return $this->first($rel)?->getHref();
    160             }
    161
    162             /**
    163              * @template T of MessageInterface
    164              *
    165              * @param T $message
    166              *
    167              * @return T
    168              */
    169             #[NoDiscard]
+   170     8x      public function addTo(MessageInterface $message): MessageInterface
    171             {
+   172     8x          return $this->links === [] ? $message : $message->withAddedHeader('Link', Writer::write($this->links));
    173             }
    174
    175             #[Override]
+   176    24x      public function __toString(): string
    177             {
+   178    24x          return Writer::write($this->links);
    179             }
    180
    181             /** @return Iterator<int, LinkInterface> */
    182             #[Override]
+   183     1x      public function getIterator(): Iterator
    184             {
+   185     1x          return new ArrayIterator($this->links);
    186             }
    187
    188             #[Override]
+   189     8x      public function count(): int
    190             {
+   191     8x          return \count($this->links);
    192             }
    193
+   194    10x      private static function has(LinkInterface $link, string $rel): bool
    195             {
+   196    10x          if ($link instanceof Link) {
+   197    10x              return \in_array($rel, $link->getRels(), true);
    198                 }
+   199     1x          return array_any($link->getRels(), fn(string $one): bool => Rules::canonical($one) === $rel);
    200             }
    201         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
