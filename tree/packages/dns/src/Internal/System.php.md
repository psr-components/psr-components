[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `System.php`

# `packages/dns/src/Internal/System.php`

**100.0%** of lines covered: 24 of 24.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/System.php) at `ffb040d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | added | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Dns\Internal;
      6
      7         use Closure;
      8         use Override;
      9         use Psr\Clock\ClockInterface;
     10
     11         /** @internal */
     12         final class System implements Backend
     13         {
     14             private const int ALONE = 30;
     15
     16             private float $until = 0.0;
     17
     18             private bool $records = true;
     19
     20             private ?Backend $made = null;
     21
     22             /** @param Closure(): Backend $own */
+    23    45x      public function __construct(private readonly Mdns|Resolved $service, private readonly Closure $own, private readonly ClockInterface $clock, private readonly Reports $reports) {}
     24
     25             #[Override]
+    26    18x      public function addresses(string $name, Trace $trace): array
     27             {
+    28    18x          return $this->ask(static fn(Backend $backend): array => $backend->addresses($name, $trace), false);
     29             }
     30
     31             #[Override]
+    32    34x      public function records(string $name, int $type, Trace $trace): Outcome
     33             {
+    34    34x          $call = static fn(Backend $backend): Outcome => $backend->records($name, $type, $trace);
     35
+    36    34x          return $this->records ? $this->ask($call, true) : $call($this->own());
     37             }
     38
     39             #[Override]
+    40     8x      public function names(string $address, Trace $trace): Outcome
     41             {
+    42     8x          return $this->ask(static fn(Backend $backend): Outcome => $backend->names($address, $trace), false);
     43             }
     44
     45             #[Override]
+    46     6x      public function close(): void
     47             {
+    48     6x          $this->service->close();
+    49     6x          $this->own()->close();
     50             }
     51
     52             /**
     53              * @template T
     54              *
     55              * @param Closure(Backend): T $call
     56              *
     57              * @return T
     58              */
+    59    44x      private function ask(Closure $call, bool $query): mixed
     60             {
+    61    44x          if ($this->now() < $this->until) {
+    62     6x              return $call($this->own());
     63                 }
     64
     65                 try {
+    66    44x              return $call($this->service);
+    67    17x          } catch (Unusable $unusable) {
+    68    15x              if ($query && $unusable->method) {
+    69     6x                  $this->withoutRecords($unusable);
     70                     } else {
+    71    11x                  $this->leave($unusable);
     72                     }
     73
+    74    15x              return $call($this->own());
     75                 }
     76             }
     77
+    78    11x      private function leave(Unusable $unusable): void
     79             {
+    80    11x          $now = $this->now();
     81
+    82    11x          if ($now >= $this->until) {
+    83    11x              $this->until = $now + (float) self::ALONE;
+    84    11x              $this->reports->notice("{service} cannot be used, so the package's own client answers for {seconds} seconds: {reason}.", ['service' => $unusable->service, 'reason' => $unusable->reason, 'seconds' => self::ALONE]);
     85                 }
     86             }
     87
+    88     6x      private function withoutRecords(Unusable $unusable): void
     89             {
+    90     6x          if ($this->records) {
+    91     6x              $this->records = false;
+    92     6x              $this->reports->notice("{service} cannot answer queries, so the package's own client answers every query from now on: {reason}.", ['service' => $unusable->service, 'reason' => $unusable->reason]);
     93                 }
     94             }
     95
+    96    18x      private function own(): Backend
     97             {
+    98    18x          return $this->made ??= ($this->own)();
     99             }
    100
+   101    44x      private function now(): float
    102             {
+   103    44x          return (float) $this->clock->now()->format('U.u');
    104             }
    105         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
