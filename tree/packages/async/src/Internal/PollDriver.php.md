[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `PollDriver.php`

# `packages/async/src/Internal/PollDriver.php`

**100.0%** of lines covered: 166 of 166.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/async/src/Internal/PollDriver.php) at `ffb040d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | no change | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |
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
+    71   838x      public function __construct(string $family = PHP_OS_FAMILY)
     72             {
+    73   838x          $this->zero = Duration::fromNanoseconds(0);
+    74   838x          $this->bound = Duration::fromNanoseconds(self::BOUND);
+    75   838x          $this->foresees = $family !== 'Linux';
     76             }
     77
     78             #[Override]
+    79   712x      public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
     80             {
+    81   712x          if (!is_resource($stream) || (!isset($this->streams[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
+    82    10x              throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
     83                 }
     84
+    85   710x          $id = (int) $stream;
+    86   710x          $bit = $write ? 2 : 1;
     87
+    88   710x          if ((($this->masks[$id] ?? 0) & $bit) === 0 && !isset($this->unpolled[$id])) {
+    89   710x              $this->widen($stream, $id, $bit);
     90                 }
     91
+    92   710x          if (!$write && !$blocked && !isset($this->unpolled[$id])) {
+    93   634x              self::fill($stream);
     94                 }
     95
+    96   710x          $this->waiters[$write ? -$id : $id][++$this->armed] = $waiter;
+    97   710x          ++$this->watching;
     98             }
     99
    100             #[Override]
+   101   427x      public function unwatch(mixed $stream, bool $write, object $waiter): void
    102             {
+   103   427x          $id = (int) $stream;
+   104   427x          $key = $write ? -$id : $id;
+   105   427x          $armed = array_search($waiter, $this->waiters[$key] ?? [], true);
    106
+   107   427x          if ($armed === false) {
+   108     7x              return;
    109                 }
    110
+   111   422x          unset($this->waiters[$key][$armed]);
+   112   422x          --$this->watching;
    113
+   114   422x          if ($this->waiters[$key] !== []) {
+   115     2x              return;
    116                 }
    117
+   118   422x          unset($this->waiters[$key]);
+   119   422x          $this->lingering[$id] = true;
    120             }
    121
    122             #[Override]
+   123   791x      public function watching(): int
    124             {
+   125   791x          if ($this->lingering !== []) {
+   126   633x              $this->settle();
    127                 }
    128
+   129   791x          return $this->watching;
    130             }
    131
    132             #[Override]
+   133   582x      public function operations(): Operations
    134             {
+   135   582x          return $this->operations ??= new StreamOperations();
    136             }
    137
    138             #[Override]
+   139   718x      public function wait(?int $nanoseconds): array
    140             {
+   141   718x          if ($this->lingering !== []) {
+   142   116x              $this->settle();
    143                 }
    144
+   145   718x          if ($this->streams === []) {
+   146    69x              self::idle($nanoseconds);
    147
+   148    69x              return [];
    149                 }
    150
+   151   695x          $context = $this->context();
    152
+   153   695x          if ($this->unpolled !== [] || $nanoseconds === 0) {
+   154   567x              $timeout = $this->zero;
+   155   609x          } elseif ($nanoseconds === null) {
+   156    44x              $timeout = $this->bound;
    157                 } else {
+   158   596x              $timeout = Duration::fromNanoseconds($nanoseconds < self::LONGEST ? $nanoseconds : self::LONGEST);
    159                 }
    160
    161                 try {
+   162   695x              $watchers = $context->wait($timeout);
+   163     5x          } catch (FailedPollWaitException $failure) {
+   164     5x              if ($failure->getCode() !== FailedPollWaitException::ERROR_INTERRUPTED) {
+   165     1x                  throw $failure;
    166                     }
    167
+   168     5x              return [];
    169                 }
    170
+   171   692x          $waiters = [];
    172
+   173   692x          foreach ($watchers as $watcher) {
    174                     /** @var int $id */
+   175   656x              $id = $watcher->getData();
    176
+   177   656x              if (isset($this->waiters[$id], $this->waiters[-$id])) {
+   178    11x                  $write = $watcher->hasTriggered(Event::Write);
+   179    11x                  $read = !$write || $watcher->hasTriggered(Event::Read);
    180                     } else {
+   181   652x                  $read = isset($this->waiters[$id]);
+   182   652x                  $write = !$read;
    183                     }
    184
+   185   656x              if ($read) {
+   186   618x                  $waiters += $this->waiters[$id];
+   187   618x                  unset($this->waiters[$id]);
    188                     }
    189
+   190   656x              if ($write) {
+   191   274x                  $waiters += $this->waiters[-$id] ?? [];
+   192   274x                  unset($this->waiters[-$id]);
    193                     }
    194
+   195   656x              $this->lingering[$id] = true;
    196                 }
    197
+   198   692x          foreach ($this->unpolled as $id => $_) {
+   199    14x              if (is_resource($this->streams[$id])) {
+   200    12x                  $waiters += ($this->waiters[$id] ?? []) + ($this->waiters[-$id] ?? []);
    201                     } else {
+   202     2x                  $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
    203                     }
    204
+   205    14x              unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->unpolled[$id]);
    206                 }
    207
+   208   692x          if ($waiters === []) {
+   209   388x              if ($timeout === $this->bound) {
+   210     1x                  $this->forget();
    211                     }
    212
+   213   388x              return [];
    214                 }
    215
+   216   668x          $this->watching -= count($waiters);
+   217   668x          ksort($waiters);
    218
+   219   668x          return array_values($waiters);
    220             }
    221
+   222  1480x      public static function shed(): void
    223             {
+   224  1480x          if (!self::$live instanceof WeakMap) {
+   225     2x              return;
    226                 }
    227
+   228  1478x          $process = (int) getmypid();
    229
+   230  1478x          foreach (self::$live as $driver => $_) {
+   231   455x              if ($driver->context instanceof Context && $driver->process !== $process) {
+   232    11x                  $driver->context = null;
+   233    11x                  $driver->watchers = [];
    234                     }
    235                 }
    236             }
    237
+   238   710x      private function context(): Context
    239             {
+   240   710x          $process = (int) getmypid();
    241
+   242   710x          if ($this->context instanceof Context && $this->process === $process) {
+   243   701x              return $this->context;
    244                 }
    245
+   246   710x          self::shed();
    247
+   248   710x          if (!$this->context instanceof Context) {
+   249   710x              if (!self::$live instanceof WeakMap) {
+   250     2x                  self::$live = new WeakMap();
+   251     2x                  register_shutdown_function(self::release(...));
    252                     }
    253
+   254   710x              self::$live[$this] = true;
    255                 }
    256
+   257   710x          $inherited = array_keys($this->masks);
+   258   710x          $this->context = null;
+   259   710x          $this->watchers = [];
+   260   710x          $context = new Context();
+   261   710x          $this->context = $context;
+   262   710x          $this->process = $process;
    263
+   264   710x          foreach ($inherited as $id) {
+   265     7x              $events = $this->events($id);
+   266     7x              unset($this->masks[$id], $this->lingering[$id]);
    267
+   268     7x              if ($events === 0) {
+   269     2x                  unset($this->streams[$id]);
+   270     5x              } elseif (is_resource($this->streams[$id])) {
+   271     5x                  $this->watchers[$id] = $context->add(new StreamPollHandle($this->streams[$id]), self::EVENTS[$events], $id);
+   272     5x                  $this->masks[$id] = $events;
    273                     }
    274                 }
    275
+   276   710x          return $context;
    277             }
    278
    279             /**
    280              * @param resource $stream
    281              * @param int<1, 2> $bit
    282              */
+   283   710x      private function widen(mixed $stream, int $id, int $bit): void
    284             {
+   285   710x          $context = $this->context();
+   286   710x          $watcher = $this->watchers[$id] ?? null;
    287
+   288   710x          if (!$watcher instanceof Watcher) {
+   289   710x              $this->add($context, $stream, $id, $bit);
    290
+   291   710x              return;
    292                 }
    293
+   294   101x          $watcher->modifyEvents(self::EVENTS[3]);
+   295   101x          $this->masks[$id] = 3;
    296             }
    297
+   298   642x      private function settle(): void
    299             {
+   300   642x          $checked = false;
    301
+   302   642x          foreach ($this->lingering as $id => $_) {
+   303   642x              $events = $this->events($id);
    304
+   305   642x              if ($events === ($this->masks[$id] ?? $events)) {
+   306   401x                  if ($events === 0) {
+   307     1x                      unset($this->streams[$id], $this->unpolled[$id]);
    308                         }
    309
+   310   401x                  continue;
    311                     }
    312
+   313   637x              if (!$checked) {
+   314   637x                  $checked = true;
+   315   637x                  $this->context();
    316                     }
    317
+   318   637x              $this->arm($id, $events);
    319                 }
    320
+   321   642x          $this->lingering = [];
    322             }
    323
    324             /**
    325              * @param resource $stream
    326              * @param int<1, 3> $events
    327              */
+   328   710x      private function add(Context $context, mixed $stream, int $id, int $events): void
    329             {
+   330   710x          if ($this->foresees && self::regular($stream)) {
+   331     5x              $this->unpolled[$id] = true;
+   332     5x              $this->streams[$id] = $stream;
    333
+   334     5x              return;
    335                 }
    336
    337                 try {
+   338   706x              $this->watchers[$id] = @$context->add(new StreamPollHandle($stream), self::EVENTS[$events], $id);
+   339   697x              $this->masks[$id] = $events;
+   340    17x          } catch (InvalidHandleException) {
+   341     6x              throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
+   342    11x          } catch (FailedHandleAddException $failure) {
+   343    11x              if (!self::unpollable($stream)) {
+   344     1x                  throw $failure;
    345                     }
    346
+   347    10x              $this->unpolled[$id] = true;
    348                 }
    349
+   350   706x          $this->streams[$id] = $stream;
    351             }
    352
    353             /** @param int<0, 3> $events */
+   354   637x      private function arm(int $id, int $events): void
    355             {
+   356   637x          $watcher = $this->watchers[$id] ?? null;
    357
+   358   637x          if ($watcher instanceof Watcher && $watcher->isActive()) {
+   359   448x              if ($events === 0) {
+   360   437x                  $watcher->remove();
    361                     } else {
+   362    94x                  $watcher->modifyEvents(self::EVENTS[$events]);
    363                     }
    364                 }
    365
+   366   637x          if ($events === 0) {
+   367   634x              unset($this->streams[$id], $this->watchers[$id], $this->masks[$id], $this->unpolled[$id]);
    368                 } else {
+   369    94x              $this->masks[$id] = $events;
    370                 }
    371             }
    372
    373             /** @return int<0, 3> */
+   374   647x      private function events(int $id): int
    375             {
+   376   647x          return (isset($this->waiters[$id]) ? 1 : 0) | (isset($this->waiters[-$id]) ? 2 : 0);
    377             }
    378
+   379     1x      private function forget(): void
    380             {
+   381     1x          foreach ($this->streams as $id => $stream) {
+   382     1x              if (!is_resource($stream)) {
+   383     1x                  $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
+   384     1x                  unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->watchers[$id], $this->masks[$id]);
    385                     }
    386                 }
    387             }
    388
+   389     2x      private static function release(): void
    390             {
+   391     2x          $process = (int) getmypid();
    392
+   393     2x          foreach (self::$live ?? [] as $driver => $_) {
+   394     2x              if ($driver->process !== $process) {
+   395     2x                  $driver->context = null;
+   396     2x                  $driver->watchers = [];
+   397     2x                  $driver->masks = [];
+   398     2x                  $driver->lingering = [];
    399                     }
    400                 }
    401             }
    402
    403             /** @param resource $stream */
+   404    42x      private static function regular(mixed $stream): bool
    405             {
+   406    42x          return isset(self::FILES[stream_get_meta_data($stream)['stream_type']]) && ((fstat($stream)['mode'] ?? 0) & 0o170000) === 0o100000;
    407             }
    408
    409             /** @param resource $stream */
+   410    11x      private static function unpollable(mixed $stream): bool
    411             {
+   412    11x          $stat = fstat($stream);
    413
+   414    11x          return $stat !== false && isset(self::UNPOLLABLE[$stat['mode'] & 0o170000]);
    415             }
    416
    417             /** @param resource $stream */
+   418   634x      private static function fill(mixed $stream): void
    419             {
+   420   634x          $meta = stream_get_meta_data($stream);
    421
+   422   634x          if (!isset($meta['crypto']) || $meta['unread_bytes'] > 0) {
+   423   632x              return;
    424                 }
    425
+   426    15x          $read = [$stream];
+   427    15x          $write = null;
+   428    15x          $except = null;
+   429    15x          @stream_select($read, $write, $except, 0);
    430             }
    431
+   432    69x      private static function idle(?int $nanoseconds): void
    433             {
+   434    69x          if ($nanoseconds !== null && $nanoseconds > 0) {
+   435    43x              time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    436                 }
    437             }
    438         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
