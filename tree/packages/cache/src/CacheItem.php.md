[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [cache](../README.md) / [src](README.md) / `CacheItem.php`

# `packages/cache/src/CacheItem.php`

**100.0%** of lines covered: 28 of 28.

[View on GitHub](https://github.com/psr-components/psr-components/blob/63462f3430b145637ef487b8636771a83232d3c6/packages/cache/src/CacheItem.php) at `63462f3`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Cache;
      6
      7         use DateInterval;
      8         use DateTimeImmutable;
      9         use DateTimeInterface;
     10         use Override;
     11         use Psr\Cache\CacheItemInterface;
     12         use Psr\Clock\ClockInterface;
     13         use PsrComponents\Cache\Exceptions\InvalidTag;
     14         use PsrComponents\Cache\Internal\Keys;
     15         use PsrComponents\Clock\SystemClock;
     16
     17         final class CacheItem implements CacheItemInterface
     18         {
     19             public ?DateTimeImmutable $expiresAt {
     20                 get => $this->explicit ? $this->until ?? $this->materialize() : $this->defaultExpiration();
     21             }
     22
     23             /** @var list<string> */
     24             public private(set) array $tags = [];
     25
     26             private string $key = '';
     27
     28             private mixed $value = null;
     29
     30             private ?DateTimeImmutable $until = null;
     31
     32             private ?float $stamp = null;
     33
     34             private bool $explicit;
     35
+    36  1856x      private function __construct(
     37                 private readonly ClockInterface $clock,
     38                 private readonly ?int $defaultLifetime,
     39                 private readonly bool $hit,
     40             ) {
+    41  1856x          $this->explicit = $hit;
     42             }
     43
     44             #[Override]
+    45   510x      public function getKey(): string
     46             {
+    47   510x          return $this->key;
     48             }
     49
     50             #[Override]
+    51   584x      public function get(): mixed
     52             {
+    53   584x          return $this->value;
     54             }
     55
     56             #[Override]
+    57   171x      public function isHit(): bool
     58             {
+    59   171x          return $this->hit;
     60             }
     61
     62             #[Override]
+    63   509x      public function set(mixed $value): static
     64             {
+    65   509x          $this->value = $value;
     66
+    67   509x          return $this;
     68             }
     69
     70             #[Override]
+    71   159x      public function expiresAt(?DateTimeInterface $expiration): static
     72             {
+    73   159x          $this->until = $expiration instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($expiration) : null;
+    74   159x          $this->stamp = null;
+    75   159x          $this->explicit = $this->until instanceof DateTimeImmutable;
     76
+    77   159x          return $this;
     78             }
     79
     80             #[Override]
+    81    47x      public function expiresAfter(int|DateInterval|null $time): static
     82             {
+    83    47x          if ($time === null) {
+    84     6x              return $this->expiresAt(null);
     85                 }
     86
+    87    43x          if (is_int($time) && $this->clock instanceof SystemClock) {
+    88    14x              $this->until = null;
+    89    14x              $this->stamp = microtime(true) + (float) $time;
+    90    14x              $this->explicit = true;
     91
+    92    14x              return $this;
     93                 }
     94
+    95    29x          $now = $this->clock->now();
     96
+    97    29x          return $this->expiresAt($time instanceof DateInterval ? $now->add($time) : $now->modify(sprintf('%+d seconds', $time)));
     98             }
     99
    100             /**
    101              * @throws InvalidTag
    102              */
+   103   105x      public function tag(string ...$tags): static
    104             {
+   105   105x          foreach ($tags as $tag) {
+   106   105x              Keys::tag($tag);
    107                 }
    108
+   109   104x          $this->tags = array_values(array_unique([...$this->tags, ...$tags]));
    110
+   111   104x          return $this;
    112             }
    113
+   114    59x      private function materialize(): ?DateTimeImmutable
    115             {
+   116    59x          if ($this->stamp === null) {
+   117    44x              return null;
    118                 }
    119
+   120    16x          $time = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $this->stamp));
    121
+   122    16x          return $this->until = $time === false ? null : $time->setTimezone($this->clock->now()->getTimezone());
    123             }
    124
+   125   274x      private function defaultExpiration(): ?DateTimeImmutable
    126             {
+   127   274x          return $this->defaultLifetime === null ? null : $this->clock->now()->modify(sprintf('%+d seconds', $this->defaultLifetime));
    128             }
    129         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
