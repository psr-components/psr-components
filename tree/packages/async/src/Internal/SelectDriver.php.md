[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `SelectDriver.php`

# `packages/async/src/Internal/SelectDriver.php`

**100.0%** of lines covered: 90 of 90.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/async/src/Internal/SelectDriver.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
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
      7         use Closure;
      8         use Override;
      9         use PsrComponents\Async\Exceptions\DescriptorLimit;
     10         use PsrComponents\Async\Exceptions\InvalidOption;
     11         use TypeError;
     12         use ValueError;
     13
     14         /** @internal */
     15         final class SelectDriver implements Driver
     16         {
     17             private const int LIMIT = 1_024;
     18
     19             private const int LONGEST = 86_400_000_000_000;
     20
     21             private const array STREAMS = ['resource (stream)' => true, 'resource (persistent stream)' => true];
     22
     23             /** @var array<int, resource> */
     24             private array $read = [];
     25
     26             /** @var array<int, resource> */
     27             private array $write = [];
     28
     29             /** @var array<int, array<int, object>> */
     30             private array $waiters = [];
     31
     32             /** @var array<int, true> */
     33             private array $checked = [];
     34
     35             private int $armed = 0;
     36
     37             private int $watching = 0;
     38
     39             private ?Operations $operations = null;
     40
     41             /** @var (Closure(): bool)|null */
     42             private static ?Closure $quiet = null;
     43
     44             #[Override]
+    45  1980x      public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
     46             {
+    47  1980x          if (!is_resource($stream) || (!isset($this->checked[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
+    48    11x              throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
     49                 }
     50
+    51  1978x          $id = (int) $stream;
     52
+    53  1978x          if (!isset($this->checked[$id])) {
+    54  1978x              $this->check($stream, $id);
     55                 }
     56
+    57  1967x          if ($write) {
+    58  1021x              $this->write[$id] = $stream;
+    59  1021x              $this->waiters[-$id][++$this->armed] = $waiter;
     60                 } else {
+    61  1866x              $this->read[$id] = $stream;
+    62  1866x              $this->waiters[$id][++$this->armed] = $waiter;
     63                 }
     64
+    65  1967x          ++$this->watching;
     66             }
     67
     68             #[Override]
+    69   795x      public function unwatch(mixed $stream, bool $write, object $waiter): void
     70             {
+    71   795x          $key = $write ? -(int) $stream : (int) $stream;
+    72   795x          $armed = array_search($waiter, $this->waiters[$key] ?? [], true);
     73
+    74   795x          if ($armed === false) {
+    75    10x              return;
     76                 }
     77
+    78   786x          unset($this->waiters[$key][$armed]);
+    79   786x          --$this->watching;
     80
+    81   786x          if ($this->waiters[$key] !== []) {
+    82     1x              return;
     83                 }
     84
+    85   786x          unset($this->waiters[$key]);
     86
+    87   786x          if ($write) {
+    88    60x              unset($this->write[-$key]);
     89                 } else {
+    90   734x              unset($this->read[$key]);
     91                 }
     92             }
     93
     94             #[Override]
+    95  2548x      public function watching(): int
     96             {
+    97  2548x          return $this->watching;
     98             }
     99
    100             #[Override]
+   101   518x      public function readable(mixed $stream): ?bool
    102             {
+   103   518x          return self::readableNow($stream);
    104             }
    105
    106             /** @param resource $stream */
+   107   566x      public static function readableNow(mixed $stream): ?bool
    108             {
+   109   566x          $read = [$stream];
+   110   566x          $write = null;
+   111   566x          $except = null;
+   112   566x          set_error_handler(self::$quiet ??= static fn(): bool => true);
    113
    114                 try {
+   115   566x              $ready = stream_select($read, $write, $except, 0);
    116                 } finally {
+   117   566x              restore_error_handler();
    118                 }
    119
+   120   566x          return $ready === false ? null : $ready > 0;
    121             }
    122
    123             #[Override]
+   124  1900x      public function operations(): Operations
    125             {
+   126  1900x          return $this->operations ??= new StreamOperations();
    127             }
    128
    129             #[Override]
+   130  2057x      public function wait(?int $nanoseconds): array
    131             {
+   132  2057x          if ($nanoseconds > self::LONGEST) {
+   133     3x              $nanoseconds = self::LONGEST;
    134                 }
    135
+   136  2057x          if ($this->read === [] && $this->write === []) {
+   137   219x              self::idle($nanoseconds);
    138
+   139   219x              return [];
    140                 }
    141
+   142  1940x          $read = $this->read;
+   143  1940x          $write = $this->write;
+   144  1940x          $except = null;
    145
    146                 try {
+   147  1940x              $ready = @stream_select($read, $write, $except, $nanoseconds === null ? null : intdiv($nanoseconds, 1_000_000_000), $nanoseconds === null ? null : intdiv($nanoseconds % 1_000_000_000 + 999, 1_000));
+   148     8x          } catch (TypeError) {
+   149     3x              $this->forget();
    150
+   151     3x              return $this->wait(0);
+   152     5x          } catch (ValueError) {
+   153     5x              $this->forget();
+   154     5x              self::idle($nanoseconds);
    155
+   156     5x              return [];
    157                 }
    158
+   159  1935x          if ($ready === false || $ready === 0) {
+   160   737x              return [];
    161                 }
    162
+   163  1885x          $waiters = [];
    164
    165                 /** @var array<int, resource> $read */
+   166  1885x          foreach ($read as $id => $_) {
+   167  1779x              $waiters += $this->waiters[$id];
+   168  1779x              unset($this->waiters[$id], $this->read[$id]);
    169                 }
    170
    171                 /** @var array<int, resource> $write */
+   172  1885x          foreach ($write as $id => $_) {
+   173  1001x              $waiters += $this->waiters[-$id];
+   174  1001x              unset($this->waiters[-$id], $this->write[$id]);
    175                 }
    176
+   177  1885x          $this->watching -= count($waiters);
    178
+   179  1885x          if ($ready > 1) {
+   180   338x              ksort($waiters);
    181                 }
    182
+   183  1885x          return array_values($waiters);
    184             }
    185
    186             /** @param resource $stream */
+   187  1978x      private function check(mixed $stream, int $id): void
    188             {
+   189  1978x          $read = [$stream];
+   190  1978x          $write = null;
+   191  1978x          $except = null;
+   192  1978x          $warned = false;
+   193  1978x          set_error_handler(static function () use (&$warned): bool {
+   194    17x              $warned = true;
    195
+   196    17x              return true;
+   197  1978x          });
    198
    199                 try {
+   200  1978x              $ready = stream_select($read, $write, $except, 0);
+   201     3x          } catch (ValueError) {
+   202     3x              $ready = null;
    203                 } finally {
+   204  1978x              restore_error_handler();
    205                 }
    206
+   207  1978x          if ($ready === false) {
+   208    14x              throw new DescriptorLimit(self::LIMIT);
    209                 }
    210
+   211  1967x          if ($warned) {
+   212     3x              throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
    213                 }
    214
+   215  1967x          if (count($this->checked) === self::LIMIT) {
+   216     5x              $this->checked = [];
    217                 }
    218
+   219  1967x          $this->checked[$id] = true;
    220             }
    221
+   222     8x      private function forget(): void
    223             {
+   224     8x          $closed = static fn(mixed $stream): bool => !is_resource($stream);
    225
+   226     8x          foreach (array_filter($this->read, $closed) as $id => $_) {
+   227     8x              $this->watching -= count($this->waiters[$id]);
+   228     8x              unset($this->waiters[$id], $this->read[$id]);
    229                 }
    230
+   231     8x          foreach (array_filter($this->write, $closed) as $id => $_) {
+   232     2x              $this->watching -= count($this->waiters[-$id]);
+   233     2x              unset($this->waiters[-$id], $this->write[$id]);
    234                 }
    235             }
    236
+   237   223x      private static function idle(?int $nanoseconds): void
    238             {
+   239   223x          if ($nanoseconds !== null && $nanoseconds > 0) {
+   240   199x              time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    241                 }
    242             }
    243         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
