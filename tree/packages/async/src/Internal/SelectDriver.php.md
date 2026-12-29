[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `SelectDriver.php`

# `packages/async/src/Internal/SelectDriver.php`

**100.0%** of lines covered: 82 of 82.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Internal/SelectDriver.php) at `c86345e`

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
+    41  1371x      public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
     42             {
+    43  1371x          if (!is_resource($stream) || (!isset($this->checked[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
+    44    11x              throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
     45                 }
     46
+    47  1369x          $id = (int) $stream;
     48
+    49  1369x          if (!isset($this->checked[$id])) {
+    50  1369x              $this->check($stream, $id);
     51                 }
     52
+    53  1364x          if ($write) {
+    54   813x              $this->write[$id] = $stream;
+    55   813x              $this->waiters[-$id][++$this->armed] = $waiter;
     56                 } else {
+    57  1288x              $this->read[$id] = $stream;
+    58  1288x              $this->waiters[$id][++$this->armed] = $waiter;
     59                 }
     60
+    61  1364x          ++$this->watching;
     62             }
     63
     64             #[Override]
+    65   320x      public function unwatch(mixed $stream, bool $write, object $waiter): void
     66             {
+    67   320x          $key = $write ? -(int) $stream : (int) $stream;
+    68   320x          $armed = array_search($waiter, $this->waiters[$key] ?? [], true);
     69
+    70   320x          if ($armed === false) {
+    71     9x              return;
     72                 }
     73
+    74   312x          unset($this->waiters[$key][$armed]);
+    75   312x          --$this->watching;
     76
+    77   312x          if ($this->waiters[$key] !== []) {
+    78     2x              return;
     79                 }
     80
+    81   312x          unset($this->waiters[$key]);
     82
+    83   312x          if ($write) {
+    84    43x              unset($this->write[-$key]);
     85                 } else {
+    86   278x              unset($this->read[$key]);
     87                 }
     88             }
     89
     90             #[Override]
+    91  1645x      public function watching(): int
     92             {
+    93  1645x          return $this->watching;
     94             }
     95
     96             #[Override]
+    97   246x      public function operations(): Operations
     98             {
+    99   246x          return $this->operations ??= new StreamOperations();
    100             }
    101
    102             #[Override]
+   103  1413x      public function wait(?int $nanoseconds): array
    104             {
+   105  1413x          if ($nanoseconds > self::LONGEST) {
+   106     3x              $nanoseconds = self::LONGEST;
    107                 }
    108
+   109  1413x          if ($this->read === [] && $this->write === []) {
+   110   154x              self::idle($nanoseconds);
    111
+   112   154x              return [];
    113                 }
    114
+   115  1347x          $read = $this->read;
+   116  1347x          $write = $this->write;
+   117  1347x          $except = null;
    118
    119                 try {
+   120  1347x              $ready = @stream_select($read, $write, $except, $nanoseconds === null ? null : intdiv($nanoseconds, 1_000_000_000), $nanoseconds === null ? null : intdiv($nanoseconds % 1_000_000_000 + 999, 1_000));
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
+   132  1342x          if ($ready === false || $ready === 0) {
+   133   341x              return [];
    134                 }
    135
+   136  1302x          $waiters = [];
    137
    138                 /** @var array<int, resource> $read */
+   139  1302x          foreach ($read as $id => $_) {
+   140  1219x              $waiters += $this->waiters[$id];
+   141  1219x              unset($this->waiters[$id], $this->read[$id]);
    142                 }
    143
    144                 /** @var array<int, resource> $write */
+   145  1302x          foreach ($write as $id => $_) {
+   146   790x              $waiters += $this->waiters[-$id];
+   147   790x              unset($this->waiters[-$id], $this->write[$id]);
    148                 }
    149
+   150  1302x          $this->watching -= count($waiters);
    151
+   152  1302x          if ($ready > 1) {
+   153    92x              ksort($waiters);
    154                 }
    155
+   156  1302x          return array_values($waiters);
    157             }
    158
    159             /** @param resource $stream */
+   160  1369x      private function check(mixed $stream, int $id): void
    161             {
+   162  1369x          $read = [$stream];
+   163  1369x          $write = null;
+   164  1369x          $except = null;
+   165  1369x          $warned = false;
+   166  1369x          set_error_handler(static function () use (&$warned): bool {
+   167     9x              $warned = true;
    168
+   169     9x              return true;
+   170  1369x          });
    171
    172                 try {
+   173  1369x              $ready = stream_select($read, $write, $except, -1);
+   174  1364x          } catch (ValueError) {
+   175  1364x              $ready = null;
    176                 } finally {
+   177  1369x              restore_error_handler();
    178                 }
    179
+   180  1369x          if ($ready === false) {
+   181     6x              throw new DescriptorLimit(self::LIMIT);
    182                 }
    183
+   184  1364x          if ($warned) {
+   185     3x              throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
    186                 }
    187
+   188  1364x          if (count($this->checked) === self::LIMIT) {
+   189     1x              $this->checked = [];
    190                 }
    191
+   192  1364x          $this->checked[$id] = true;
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
+   210   158x      private static function idle(?int $nanoseconds): void
    211             {
+   212   158x          if ($nanoseconds !== null && $nanoseconds > 0) {
+   213   138x              time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    214                 }
    215             }
    216         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
