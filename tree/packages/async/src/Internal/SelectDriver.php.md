[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `SelectDriver.php`

# `packages/async/src/Internal/SelectDriver.php`

**100.0%** of lines covered: 82 of 82.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Internal/SelectDriver.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-29 | no change | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |
| 2026-12-26 | added | 100.0% | [#102 feat\(async\): add the core runtime](https://github.com/psr-components/psr-components/pull/102) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Internal;
      6
      7         use Override;
      8         use PsrComponents\Async\Exceptions\DescriptorLimit;
      9         use PsrComponents\Async\Exceptions\InvalidOption;
     10         use TypeError;
     11         use ValueError;
     12
     13         /** @internal */
     14         final class SelectDriver implements Driver
     15         {
     16             private const int LIMIT = 1_024;
     17
     18             private const int LONGEST = 86_400_000_000_000;
     19
     20             private const array STREAMS = ['resource (stream)' => true, 'resource (persistent stream)' => true];
     21
     22             /** @var array<int, resource> */
     23             private array $read = [];
     24
     25             /** @var array<int, resource> */
     26             private array $write = [];
     27
     28             /** @var array<int, array<int, object>> */
     29             private array $waiters = [];
     30
     31             /** @var array<int, true> */
     32             private array $checked = [];
     33
     34             private int $armed = 0;
     35
     36             private int $watching = 0;
     37
     38             private ?Operations $operations = null;
     39
     40             #[Override]
+    41  1876x      public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
     42             {
+    43  1876x          if (!is_resource($stream) || (!isset($this->checked[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
+    44    11x              throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
     45                 }
     46
+    47  1874x          $id = (int) $stream;
     48
+    49  1874x          if (!isset($this->checked[$id])) {
+    50  1874x              $this->check($stream, $id);
     51                 }
     52
+    53  1868x          if ($write) {
+    54  1018x              $this->write[$id] = $stream;
+    55  1018x              $this->waiters[-$id][++$this->armed] = $waiter;
     56                 } else {
+    57  1764x              $this->read[$id] = $stream;
+    58  1764x              $this->waiters[$id][++$this->armed] = $waiter;
     59                 }
     60
+    61  1868x          ++$this->watching;
     62             }
     63
     64             #[Override]
+    65   744x      public function unwatch(mixed $stream, bool $write, object $waiter): void
     66             {
+    67   744x          $key = $write ? -(int) $stream : (int) $stream;
+    68   744x          $armed = array_search($waiter, $this->waiters[$key] ?? [], true);
     69
+    70   744x          if ($armed === false) {
+    71    10x              return;
     72                 }
     73
+    74   735x          unset($this->waiters[$key][$armed]);
+    75   735x          --$this->watching;
     76
+    77   735x          if ($this->waiters[$key] !== []) {
+    78     1x              return;
     79                 }
     80
+    81   735x          unset($this->waiters[$key]);
     82
+    83   735x          if ($write) {
+    84    60x              unset($this->write[-$key]);
     85                 } else {
+    86   683x              unset($this->read[$key]);
     87                 }
     88             }
     89
     90             #[Override]
+    91  2406x      public function watching(): int
     92             {
+    93  2406x          return $this->watching;
     94             }
     95
     96             #[Override]
+    97  1351x      public function operations(): Operations
     98             {
+    99  1351x          return $this->operations ??= new StreamOperations();
    100             }
    101
    102             #[Override]
+   103  1961x      public function wait(?int $nanoseconds): array
    104             {
+   105  1961x          if ($nanoseconds > self::LONGEST) {
+   106     3x              $nanoseconds = self::LONGEST;
    107                 }
    108
+   109  1961x          if ($this->read === [] && $this->write === []) {
+   110   209x              self::idle($nanoseconds);
    111
+   112   209x              return [];
    113                 }
    114
+   115  1851x          $read = $this->read;
+   116  1851x          $write = $this->write;
+   117  1851x          $except = null;
    118
    119                 try {
+   120  1851x              $ready = @stream_select($read, $write, $except, $nanoseconds === null ? null : intdiv($nanoseconds, 1_000_000_000), $nanoseconds === null ? null : intdiv($nanoseconds % 1_000_000_000 + 999, 1_000));
+   121     8x          } catch (TypeError) {
+   122     3x              $this->forget();
    123
+   124     3x              return $this->wait(0);
+   125     5x          } catch (ValueError) {
+   126     5x              $this->forget();
+   127     5x              self::idle($nanoseconds);
    128
+   129     5x              return [];
    130                 }
    131
+   132  1846x          if ($ready === false || $ready === 0) {
+   133   691x              return [];
    134                 }
    135
+   136  1808x          $waiters = [];
    137
    138                 /** @var array<int, resource> $read */
+   139  1808x          foreach ($read as $id => $_) {
+   140  1697x              $waiters += $this->waiters[$id];
+   141  1697x              unset($this->waiters[$id], $this->read[$id]);
    142                 }
    143
    144                 /** @var array<int, resource> $write */
+   145  1808x          foreach ($write as $id => $_) {
+   146   998x              $waiters += $this->waiters[-$id];
+   147   998x              unset($this->waiters[-$id], $this->write[$id]);
    148                 }
    149
+   150  1808x          $this->watching -= count($waiters);
    151
+   152  1808x          if ($ready > 1) {
+   153   335x              ksort($waiters);
    154                 }
    155
+   156  1808x          return array_values($waiters);
    157             }
    158
    159             /** @param resource $stream */
+   160  1874x      private function check(mixed $stream, int $id): void
    161             {
+   162  1874x          $read = [$stream];
+   163  1874x          $write = null;
+   164  1874x          $except = null;
+   165  1874x          $warned = false;
+   166  1874x          set_error_handler(static function () use (&$warned): bool {
+   167    11x              $warned = true;
    168
+   169    11x              return true;
+   170  1874x          });
    171
    172                 try {
+   173  1874x              $ready = stream_select($read, $write, $except, 0);
+   174     3x          } catch (ValueError) {
+   175     3x              $ready = null;
    176                 } finally {
+   177  1874x              restore_error_handler();
    178                 }
    179
+   180  1874x          if ($ready === false) {
+   181     8x              throw new DescriptorLimit(self::LIMIT);
    182                 }
    183
+   184  1868x          if ($warned) {
+   185     3x              throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
    186                 }
    187
+   188  1868x          if (count($this->checked) === self::LIMIT) {
+   189     5x              $this->checked = [];
    190                 }
    191
+   192  1868x          $this->checked[$id] = true;
    193             }
    194
+   195     8x      private function forget(): void
    196             {
+   197     8x          $closed = static fn(mixed $stream): bool => !is_resource($stream);
    198
+   199     8x          foreach (array_filter($this->read, $closed) as $id => $_) {
+   200     8x              $this->watching -= count($this->waiters[$id]);
+   201     8x              unset($this->waiters[$id], $this->read[$id]);
    202                 }
    203
+   204     8x          foreach (array_filter($this->write, $closed) as $id => $_) {
+   205     2x              $this->watching -= count($this->waiters[-$id]);
+   206     2x              unset($this->waiters[-$id], $this->write[$id]);
    207                 }
    208             }
    209
+   210   213x      private static function idle(?int $nanoseconds): void
    211             {
+   212   213x          if ($nanoseconds !== null && $nanoseconds > 0) {
+   213   193x              time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    214                 }
    215             }
    216         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
