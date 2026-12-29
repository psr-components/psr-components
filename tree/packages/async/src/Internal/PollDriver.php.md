[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `PollDriver.php`

# `packages/async/src/Internal/PollDriver.php`

**100.0%** of lines covered: 158 of 158.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Internal/PollDriver.php) at `c86345e`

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
      7         use Io\Poll\Context;
      8         use Io\Poll\Event;
      9         use Io\Poll\FailedHandleAddException;
     10         use Io\Poll\FailedPollWaitException;
     11         use Io\Poll\InvalidHandleException;
     12         use Io\Poll\Watcher;
     13         use Override;
     14         use PsrComponents\Async\Exceptions\InvalidOption;
     15         use StreamPollHandle;
     16         use Time\Duration;
     17         use WeakMap;
     18
     19         /** @internal */
     20         final class PollDriver implements Driver
     21         {
     22             private const int LONGEST = 86_400_000_000_000;
     23
     24             private const int BOUND = 1_000_000_000;
     25
     26             private const array STREAMS = ['resource (stream)' => true, 'resource (persistent stream)' => true];
     27
     28             private const array EVENTS = [1 => [Event::Read], 2 => [Event::Write], 3 => [Event::Read, Event::Write]];
     29
     30             private const array UNPOLLABLE = [0o100000 => true, 0o020000 => true, 0o060000 => true];
     31
     32             private const array FILES = ['STDIO' => true, 'TEMP' => true];
     33
     34             /** @var ?WeakMap<self, true> */
     35             private static ?WeakMap $live = null;
     36
     37             private ?Context $context = null;
     38
     39             private int $process = 0;
     40
     41             private readonly Duration $zero;
     42
     43             private readonly Duration $bound;
     44
     45             private readonly bool $foresees;
     46
     47             /** @var array<int, resource|closed-resource> */
     48             private array $streams = [];
     49
     50             /** @var array<int, Watcher> */
     51             private array $watchers = [];
     52
     53             /** @var array<int, int<1, 3>> */
     54             private array $masks = [];
     55
     56             /** @var array<int, true> */
     57             private array $lingering = [];
     58
     59             /** @var array<int, true> */
     60             private array $unpolled = [];
     61
     62             /** @var array<int, array<int, object>> */
     63             private array $waiters = [];
     64
     65             private int $armed = 0;
     66
     67             private int $watching = 0;
     68
     69             private ?Operations $operations = null;
     70
+    71   456x      public function __construct(string $family = PHP_OS_FAMILY)
     72             {
+    73   456x          $this->zero = Duration::fromNanoseconds(0);
+    74   456x          $this->bound = Duration::fromNanoseconds(self::BOUND);
+    75   456x          $this->foresees = $family !== 'Linux';
     76             }
     77
     78             #[Override]
+    79   393x      public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
     80             {
+    81   393x          if (!is_resource($stream) || (!isset($this->streams[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
+    82    10x              throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
     83                 }
     84
+    85   391x          $id = (int) $stream;
+    86   391x          $bit = $write ? 2 : 1;
     87
+    88   391x          if ((($this->masks[$id] ?? 0) & $bit) === 0 && !isset($this->unpolled[$id])) {
+    89   391x              $this->widen($stream, $id, $bit);
     90                 }
     91
+    92   391x          if (!$write && !$blocked && !isset($this->unpolled[$id])) {
+    93   318x              self::fill($stream);
     94                 }
     95
+    96   391x          $this->waiters[$write ? -$id : $id][++$this->armed] = $waiter;
+    97   391x          ++$this->watching;
     98             }
     99
    100             #[Override]
+   101   122x      public function unwatch(mixed $stream, bool $write, object $waiter): void
    102             {
+   103   122x          $id = (int) $stream;
+   104   122x          $key = $write ? -$id : $id;
+   105   122x          $armed = array_search($waiter, $this->waiters[$key] ?? [], true);
    106
+   107   122x          if ($armed === false) {
+   108     6x              return;
    109                 }
    110
+   111   118x          unset($this->waiters[$key][$armed]);
+   112   118x          --$this->watching;
    113
+   114   118x          if ($this->waiters[$key] !== []) {
+   115     2x              return;
    116                 }
    117
+   118   118x          unset($this->waiters[$key]);
+   119   118x          $this->lingering[$id] = true;
    120             }
    121
    122             #[Override]
+   123   418x      public function watching(): int
    124             {
+   125   418x          if ($this->lingering !== []) {
+   126   323x              $this->settle();
    127                 }
    128
+   129   418x          return $this->watching;
    130             }
    131
    132             #[Override]
+   133   228x      public function operations(): Operations
    134             {
+   135   228x          return $this->operations ??= new StreamOperations();
    136             }
    137
    138             #[Override]
+   139   402x      public function wait(?int $nanoseconds): array
    140             {
+   141   402x          if ($this->lingering !== []) {
+   142   115x              $this->settle();
    143                 }
    144
+   145   402x          if ($this->streams === []) {
+   146    68x              self::idle($nanoseconds);
    147
+   148    68x              return [];
    149                 }
    150
+   151   380x          $context = $this->context();
    152
+   153   380x          if ($this->unpolled !== [] || $nanoseconds === 0) {
+   154   258x              $timeout = $this->zero;
+   155   299x          } elseif ($nanoseconds === null) {
+   156    43x              $timeout = $this->bound;
    157                 } else {
+   158   287x              $timeout = Duration::fromNanoseconds($nanoseconds < self::LONGEST ? $nanoseconds : self::LONGEST);
    159                 }
    160
    161                 try {
+   162   380x              $watchers = $context->wait($timeout);
+   163     5x          } catch (FailedPollWaitException $failure) {
+   164     5x              if ($failure->getCode() !== FailedPollWaitException::ERROR_INTERRUPTED) {
+   165     1x                  throw $failure;
    166                     }
    167
+   168     5x              return [];
    169                 }
    170
+   171   377x          $waiters = [];
    172
+   173   377x          foreach ($watchers as $watcher) {
    174                     /** @var int $id */
+   175   343x              $id = $watcher->getData();
    176
+   177   343x              if (isset($this->waiters[$id], $this->waiters[-$id])) {
+   178    11x                  $write = $watcher->hasTriggered(Event::Write);
+   179    11x                  $read = !$write || $watcher->hasTriggered(Event::Read);
    180                     } else {
+   181   339x                  $read = isset($this->waiters[$id]);
+   182   339x                  $write = !$read;
    183                     }
    184
+   185   343x              if ($read) {
+   186   305x                  $waiters += $this->waiters[$id];
+   187   305x                  unset($this->waiters[$id]);
    188                     }
    189
+   190   343x              if ($write) {
+   191   233x                  $waiters += $this->waiters[-$id] ?? [];
+   192   233x                  unset($this->waiters[-$id]);
    193                     }
    194
+   195   343x              $this->lingering[$id] = true;
    196                 }
    197
+   198   377x          foreach ($this->unpolled as $id => $_) {
+   199    14x              if (is_resource($this->streams[$id])) {
+   200    12x                  $waiters += ($this->waiters[$id] ?? []) + ($this->waiters[-$id] ?? []);
    201                     } else {
+   202     2x                  $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
    203                     }
    204
+   205    14x              unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->unpolled[$id]);
    206                 }
    207
+   208   377x          if ($waiters === []) {
+   209   126x              if ($timeout === $this->bound) {
+   210     1x                  $this->forget();
    211                     }
    212
+   213   126x              return [];
    214                 }
    215
+   216   355x          $this->watching -= count($waiters);
+   217   355x          ksort($waiters);
    218
+   219   355x          return array_values($waiters);
    220             }
    221
+   222   391x      private function context(): Context
    223             {
+   224   391x          $process = (int) getmypid();
    225
+   226   391x          if ($this->context instanceof Context && $this->process === $process) {
+   227   387x              return $this->context;
    228                 }
    229
+   230   391x          if (!$this->context instanceof Context) {
+   231   391x              if (!self::$live instanceof WeakMap) {
+   232     1x                  self::$live = new WeakMap();
+   233     1x                  register_shutdown_function(self::release(...));
    234                     }
    235
+   236   391x              self::$live[$this] = true;
    237                 }
    238
+   239   391x          $inherited = array_keys($this->watchers);
+   240   391x          $this->context = null;
+   241   391x          $this->watchers = [];
+   242   391x          $context = new Context();
+   243   391x          $this->context = $context;
+   244   391x          $this->process = $process;
    245
+   246   391x          foreach ($inherited as $id) {
+   247     5x              $events = $this->events($id);
+   248     5x              unset($this->masks[$id], $this->lingering[$id]);
    249
+   250     5x              if ($events === 0) {
+   251     2x                  unset($this->streams[$id]);
+   252     3x              } elseif (is_resource($this->streams[$id])) {
+   253     3x                  $this->watchers[$id] = $context->add(new StreamPollHandle($this->streams[$id]), self::EVENTS[$events], $id);
+   254     3x                  $this->masks[$id] = $events;
    255                     }
    256                 }
    257
+   258   391x          return $context;
    259             }
    260
    261             /**
    262              * @param resource $stream
    263              * @param int<1, 2> $bit
    264              */
+   265   391x      private function widen(mixed $stream, int $id, int $bit): void
    266             {
+   267   391x          $context = $this->context();
+   268   391x          $watcher = $this->watchers[$id] ?? null;
    269
+   270   391x          if (!$watcher instanceof Watcher) {
+   271   391x              $this->add($context, $stream, $id, $bit);
    272
+   273   391x              return;
    274                 }
    275
+   276    63x          $watcher->modifyEvents(self::EVENTS[3]);
+   277    63x          $this->masks[$id] = 3;
    278             }
    279
+   280   331x      private function settle(): void
    281             {
+   282   331x          $checked = false;
    283
+   284   331x          foreach ($this->lingering as $id => $_) {
+   285   331x              $events = $this->events($id);
    286
+   287   331x              if ($events === ($this->masks[$id] ?? $events)) {
+   288   101x                  if ($events === 0) {
+   289     1x                      unset($this->streams[$id], $this->unpolled[$id]);
    290                         }
    291
+   292   101x                  continue;
    293                     }
    294
+   295   326x              if (!$checked) {
+   296   326x                  $checked = true;
+   297   326x                  $this->context();
    298                     }
    299
+   300   326x              $this->arm($id, $events);
    301                 }
    302
+   303   331x          $this->lingering = [];
    304             }
    305
    306             /**
    307              * @param resource $stream
    308              * @param int<1, 3> $events
    309              */
+   310   391x      private function add(Context $context, mixed $stream, int $id, int $events): void
    311             {
+   312   391x          if ($this->foresees && self::regular($stream)) {
+   313     5x              $this->unpolled[$id] = true;
+   314     5x              $this->streams[$id] = $stream;
    315
+   316     5x              return;
    317                 }
    318
    319                 try {
+   320   387x              $this->watchers[$id] = @$context->add(new StreamPollHandle($stream), self::EVENTS[$events], $id);
+   321   378x              $this->masks[$id] = $events;
+   322    17x          } catch (InvalidHandleException) {
+   323     6x              throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
+   324    11x          } catch (FailedHandleAddException $failure) {
+   325    11x              if (!self::unpollable($stream)) {
+   326     1x                  throw $failure;
    327                     }
    328
+   329    10x              $this->unpolled[$id] = true;
    330                 }
    331
+   332   387x          $this->streams[$id] = $stream;
    333             }
    334
    335             /** @param int<0, 3> $events */
+   336   326x      private function arm(int $id, int $events): void
    337             {
+   338   326x          $watcher = $this->watchers[$id] ?? null;
    339
+   340   326x          if ($watcher instanceof Watcher && $watcher->isActive()) {
+   341   273x              if ($events === 0) {
+   342   266x                  $watcher->remove();
    343                     } else {
+   344    56x                  $watcher->modifyEvents(self::EVENTS[$events]);
    345                     }
    346                 }
    347
+   348   326x          if ($events === 0) {
+   349   323x              unset($this->streams[$id], $this->watchers[$id], $this->masks[$id], $this->unpolled[$id]);
    350                 } else {
+   351    56x              $this->masks[$id] = $events;
    352                 }
    353             }
    354
    355             /** @return int<0, 3> */
+   356   335x      private function events(int $id): int
    357             {
+   358   335x          return (isset($this->waiters[$id]) ? 1 : 0) | (isset($this->waiters[-$id]) ? 2 : 0);
    359             }
    360
+   361     1x      private function forget(): void
    362             {
+   363     1x          foreach ($this->streams as $id => $stream) {
+   364     1x              if (!is_resource($stream)) {
+   365     1x                  $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
+   366     1x                  unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->watchers[$id], $this->masks[$id]);
    367                     }
    368                 }
    369             }
    370
+   371     2x      private static function release(): void
    372             {
+   373     2x          $process = (int) getmypid();
    374
+   375     2x          foreach (self::$live ?? [] as $driver => $_) {
+   376     2x              if ($driver->process !== $process) {
+   377     2x                  $driver->context = null;
+   378     2x                  $driver->watchers = [];
+   379     2x                  $driver->masks = [];
+   380     2x                  $driver->lingering = [];
    381                     }
    382                 }
    383             }
    384
    385             /** @param resource $stream */
+   386    41x      private static function regular(mixed $stream): bool
    387             {
+   388    41x          return isset(self::FILES[stream_get_meta_data($stream)['stream_type']]) && ((fstat($stream)['mode'] ?? 0) & 0o170000) === 0o100000;
    389             }
    390
    391             /** @param resource $stream */
+   392    11x      private static function unpollable(mixed $stream): bool
    393             {
+   394    11x          $stat = fstat($stream);
    395
+   396    11x          return $stat !== false && isset(self::UNPOLLABLE[$stat['mode'] & 0o170000]);
    397             }
    398
    399             /** @param resource $stream */
+   400   318x      private static function fill(mixed $stream): void
    401             {
+   402   318x          $meta = stream_get_meta_data($stream);
    403
+   404   318x          if (!isset($meta['crypto']) || $meta['unread_bytes'] > 0) {
+   405   316x              return;
    406                 }
    407
+   408    15x          $read = [$stream];
+   409    15x          $write = null;
+   410    15x          $except = null;
+   411    15x          @stream_select($read, $write, $except, 0);
    412             }
    413
+   414    68x      private static function idle(?int $nanoseconds): void
    415             {
+   416    68x          if ($nanoseconds !== null && $nanoseconds > 0) {
+   417    42x              time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    418                 }
    419             }
    420         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
