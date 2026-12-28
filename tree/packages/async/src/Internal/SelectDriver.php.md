[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `SelectDriver.php`

# `packages/async/src/Internal/SelectDriver.php`

**100.0%** of lines covered: 81 of 81.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/async/src/Internal/SelectDriver.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     38             #[Override]
+    39  1063x      public function watch(mixed $stream, bool $write, object $waiter): void
     40             {
+    41  1063x          if (!is_resource($stream) || (!isset($this->checked[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
+    42    11x              throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
     43                 }
     44
+    45  1061x          $id = (int) $stream;
     46
+    47  1061x          if (!isset($this->checked[$id])) {
+    48  1061x              $this->check($stream, $id);
     49                 }
     50
+    51  1058x          if ($write) {
+    52   582x              $this->write[$id] = $stream;
+    53   582x              $this->waiters[-$id][++$this->armed] = $waiter;
     54                 } else {
+    55  1004x              $this->read[$id] = $stream;
+    56  1004x              $this->waiters[$id][++$this->armed] = $waiter;
     57                 }
     58
+    59  1058x          ++$this->watching;
     60             }
     61
     62             #[Override]
+    63   220x      public function unwatch(mixed $stream, bool $write, object $waiter): void
     64             {
+    65   220x          $key = $write ? -(int) $stream : (int) $stream;
+    66   220x          $armed = array_search($waiter, $this->waiters[$key] ?? [], true);
     67
+    68   220x          if ($armed === false) {
+    69     9x              return;
     70                 }
     71
+    72   212x          unset($this->waiters[$key][$armed]);
+    73   212x          --$this->watching;
     74
+    75   212x          if ($this->waiters[$key] !== []) {
+    76     2x              return;
     77                 }
     78
+    79   212x          unset($this->waiters[$key]);
     80
+    81   212x          if ($write) {
+    82    11x              unset($this->write[-$key]);
     83                 } else {
+    84   206x              unset($this->read[$key]);
     85                 }
     86             }
     87
     88             #[Override]
+    89  1268x      public function watching(): int
     90             {
+    91  1268x          return $this->watching;
     92             }
     93
     94             #[Override]
+    95  1096x      public function wait(?int $nanoseconds): array
     96             {
+    97  1096x          if ($nanoseconds > self::LONGEST) {
+    98     3x              $nanoseconds = self::LONGEST;
     99                 }
    100
+   101  1096x          if ($this->read === [] && $this->write === []) {
+   102   105x              self::idle($nanoseconds);
    103
+   104   105x              return [];
    105                 }
    106
+   107  1049x          $read = $this->read;
+   108  1049x          $write = $this->write;
+   109  1049x          $except = null;
    110
    111                 try {
+   112  1049x              $ready = @stream_select($read, $write, $except, $nanoseconds === null ? null : intdiv($nanoseconds, 1_000_000_000), $nanoseconds === null ? null : intdiv($nanoseconds % 1_000_000_000 + 999, 1_000));
+   113     8x          } catch (TypeError) {
+   114     3x              $this->forget();
    115
+   116     3x              return $this->wait(0);
+   117     5x          } catch (ValueError) {
+   118     5x              $this->forget();
+   119     5x              self::idle($nanoseconds);
    120
+   121     5x              return [];
    122                 }
    123
+   124  1044x          if ($ready === false || $ready === 0) {
+   125   238x              return [];
    126                 }
    127
+   128  1018x          $waiters = [];
    129
    130                 /** @var array<int, resource> $read */
+   131  1018x          foreach ($read as $id => $_) {
+   132   952x              $waiters += $this->waiters[$id];
+   133   952x              unset($this->waiters[$id], $this->read[$id]);
    134                 }
    135
    136                 /** @var array<int, resource> $write */
+   137  1018x          foreach ($write as $id => $_) {
+   138   570x              $waiters += $this->waiters[-$id];
+   139   570x              unset($this->waiters[-$id], $this->write[$id]);
    140                 }
    141
+   142  1018x          $this->watching -= count($waiters);
    143
+   144  1018x          if ($ready > 1) {
+   145    31x              ksort($waiters);
    146                 }
    147
+   148  1018x          return array_values($waiters);
    149             }
    150
    151             /** @param resource $stream */
+   152  1061x      private function check(mixed $stream, int $id): void
    153             {
+   154  1061x          $read = [$stream];
+   155  1061x          $write = null;
+   156  1061x          $except = null;
+   157  1061x          $warned = false;
+   158  1061x          set_error_handler(static function () use (&$warned): bool {
+   159     7x              $warned = true;
    160
+   161     7x              return true;
+   162  1061x          });
    163
    164                 try {
+   165  1061x              $ready = stream_select($read, $write, $except, -1);
+   166  1058x          } catch (ValueError) {
+   167  1058x              $ready = null;
    168                 } finally {
+   169  1061x              restore_error_handler();
    170                 }
    171
+   172  1061x          if ($ready === false) {
+   173     4x              throw new DescriptorLimit(self::LIMIT);
    174                 }
    175
+   176  1058x          if ($warned) {
+   177     3x              throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
    178                 }
    179
+   180  1058x          if (count($this->checked) === self::LIMIT) {
+   181     1x              $this->checked = [];
    182                 }
    183
+   184  1058x          $this->checked[$id] = true;
    185             }
    186
+   187     8x      private function forget(): void
    188             {
+   189     8x          $closed = static fn(mixed $stream): bool => !is_resource($stream);
    190
+   191     8x          foreach (array_filter($this->read, $closed) as $id => $_) {
+   192     8x              $this->watching -= count($this->waiters[$id]);
+   193     8x              unset($this->waiters[$id], $this->read[$id]);
    194                 }
    195
+   196     8x          foreach (array_filter($this->write, $closed) as $id => $_) {
+   197     2x              $this->watching -= count($this->waiters[-$id]);
+   198     2x              unset($this->waiters[-$id], $this->write[$id]);
    199                 }
    200             }
    201
+   202   109x      private static function idle(?int $nanoseconds): void
    203             {
+   204   109x          if ($nanoseconds !== null && $nanoseconds > 0) {
+   205    97x              time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    206                 }
    207             }
    208         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
