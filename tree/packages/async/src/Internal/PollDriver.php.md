[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `PollDriver.php`

# `packages/async/src/Internal/PollDriver.php`

**100.0%** of lines covered: 175 of 175.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/async/src/Internal/PollDriver.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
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
     28             private const array UNPOLLABLE = [0o100000 => true, 0o020000 => true, 0o060000 => true];
     29
     30             private const array FILES = ['STDIO' => true, 'TEMP' => true];
     31
     32             /** @var ?WeakMap<self, true> */
     33             private static ?WeakMap $live = null;
     34
     35             private ?Context $context = null;
     36
     37             private ?Context $asking = null;
     38
     39             private int $process = 0;
     40
     41             private readonly Duration $zero;
     42
     43             private readonly Duration $bound;
     44
     45             private readonly bool $foresees;
     46
     47             /** @var array{1: list<Event>, 2: list<Event>, 3: list<Event>} */
     48             private readonly array $interests;
     49
     50             /** @var array<int, resource|closed-resource> */
     51             private array $streams = [];
     52
     53             /** @var array<int, Watcher> */
     54             private array $watchers = [];
     55
     56             /** @var array<int, int<1, 3>> */
     57             private array $masks = [];
     58
     59             /** @var array<int, true> */
     60             private array $lingering = [];
     61
     62             /** @var array<int, true> */
     63             private array $unpolled = [];
     64
     65             /** @var array<int, array<int, object>> */
     66             private array $waiters = [];
     67
     68             private int $armed = 0;
     69
     70             private int $watching = 0;
     71
     72             private ?Operations $operations = null;
     73
+    74  1044x      public function __construct(string $family = PHP_OS_FAMILY)
     75             {
+    76  1044x          $this->zero = Duration::fromNanoseconds(0);
+    77  1044x          $this->bound = Duration::fromNanoseconds(self::BOUND);
+    78  1044x          $this->foresees = $family !== 'Linux';
+    79  1044x          $this->interests = [1 => [Event::Read], 2 => [Event::Write], 3 => [Event::Read, Event::Write]];
     80             }
     81
     82             #[Override]
+    83   877x      public function watch(mixed $stream, bool $write, object $waiter, bool $blocked = false): void
     84             {
+    85   877x          if (!is_resource($stream) || (!isset($this->streams[(int) $stream]) && !isset(self::STREAMS[get_debug_type($stream)]))) {
+    86    10x              throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
     87                 }
     88
+    89   875x          $id = (int) $stream;
+    90   875x          $bit = $write ? 2 : 1;
     91
+    92   875x          if ((($this->masks[$id] ?? 0) & $bit) === 0 && !isset($this->unpolled[$id])) {
+    93   875x              $this->widen($stream, $id, $bit);
     94                 }
     95
+    96   875x          if (!$write && !$blocked && !isset($this->unpolled[$id])) {
+    97   787x              self::fill($stream);
     98                 }
     99
+   100   875x          $this->waiters[$write ? -$id : $id][++$this->armed] = $waiter;
+   101   875x          ++$this->watching;
    102             }
    103
    104             #[Override]
+   105   500x      public function unwatch(mixed $stream, bool $write, object $waiter): void
    106             {
+   107   500x          $id = (int) $stream;
+   108   500x          $key = $write ? -$id : $id;
+   109   500x          $armed = array_search($waiter, $this->waiters[$key] ?? [], true);
    110
+   111   500x          if ($armed === false) {
+   112     7x              return;
    113                 }
    114
+   115   495x          unset($this->waiters[$key][$armed]);
+   116   495x          --$this->watching;
    117
+   118   495x          if ($this->waiters[$key] !== []) {
+   119     2x              return;
    120                 }
    121
+   122   495x          unset($this->waiters[$key]);
+   123   495x          $this->lingering[$id] = true;
    124             }
    125
    126             #[Override]
+   127   991x      public function watching(): int
    128             {
+   129   991x          if ($this->lingering !== []) {
+   130   798x              $this->settle();
    131                 }
    132
+   133   991x          return $this->watching;
    134             }
    135
    136             #[Override]
+   137    48x      public function readable(mixed $stream): bool
    138             {
+   139    48x          return SelectDriver::readableNow($stream) ?? $this->ask($stream);
    140             }
    141
    142             #[Override]
+   143   744x      public function operations(): Operations
    144             {
+   145   744x          return $this->operations ??= new StreamOperations();
    146             }
    147
    148             #[Override]
+   149   898x      public function wait(?int $nanoseconds): array
    150             {
+   151   898x          if ($this->lingering !== []) {
+   152   149x              $this->settle();
    153                 }
    154
+   155   898x          if ($this->streams === []) {
+   156   108x              self::idle($nanoseconds);
    157
+   158   108x              return [];
    159                 }
    160
+   161   854x          $context = $this->context();
    162
+   163   854x          if ($this->unpolled !== [] || $nanoseconds === 0) {
+   164   684x              $timeout = $this->zero;
+   165   766x          } elseif ($nanoseconds === null) {
+   166    51x              $timeout = $this->bound;
    167                 } else {
+   168   750x              $timeout = Duration::fromNanoseconds($nanoseconds < self::LONGEST ? $nanoseconds : self::LONGEST);
    169                 }
    170
    171                 try {
+   172   854x              $watchers = $context->wait($timeout);
+   173     5x          } catch (FailedPollWaitException $failure) {
+   174     5x              if ($failure->getCode() !== FailedPollWaitException::ERROR_INTERRUPTED) {
+   175     1x                  throw $failure;
    176                     }
    177
+   178     5x              return [];
    179                 }
    180
+   181   851x          $waiters = [];
    182
+   183   851x          foreach ($watchers as $watcher) {
    184                     /** @var int $id */
+   185   807x              $id = $watcher->getData();
    186
+   187   807x              if (isset($this->waiters[$id], $this->waiters[-$id])) {
+   188    11x                  $write = $watcher->hasTriggered(Event::Write);
+   189    11x                  $read = !$write || $watcher->hasTriggered(Event::Read);
    190                     } else {
+   191   803x                  $read = isset($this->waiters[$id]);
+   192   803x                  $write = !$read;
    193                     }
    194
+   195   807x              if ($read) {
+   196   768x                  $waiters += $this->waiters[$id];
+   197   768x                  unset($this->waiters[$id]);
    198                     }
    199
+   200   807x              if ($write) {
+   201   344x                  $waiters += $this->waiters[-$id] ?? [];
+   202   344x                  unset($this->waiters[-$id]);
    203                     }
    204
+   205   807x              $this->lingering[$id] = true;
    206                 }
    207
+   208   851x          foreach ($this->unpolled as $id => $_) {
+   209    14x              if (is_resource($this->streams[$id])) {
+   210    12x                  $waiters += ($this->waiters[$id] ?? []) + ($this->waiters[-$id] ?? []);
    211                     } else {
+   212     2x                  $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
    213                     }
    214
+   215    14x              unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->unpolled[$id]);
    216                 }
    217
+   218   851x          if ($waiters === []) {
+   219   493x              if ($timeout === $this->bound) {
+   220     1x                  $this->forget();
    221                     }
    222
+   223   493x              return [];
    224                 }
    225
+   226   819x          $this->watching -= count($waiters);
+   227   819x          ksort($waiters);
    228
+   229   819x          return array_values($waiters);
    230             }
    231
+   232  2935x      public static function shed(): void
    233             {
+   234  2935x          if (!self::$live instanceof WeakMap) {
+   235     3x              return;
    236                 }
    237
+   238  2932x          $process = (int) getmypid();
    239
+   240  2932x          foreach (self::$live as $driver => $_) {
+   241   594x              if ($driver->context instanceof Context && $driver->process !== $process) {
+   242    12x                  $driver->asking = null;
+   243    12x                  $driver->context = null;
+   244    12x                  $driver->watchers = [];
    245                     }
    246                 }
    247             }
    248
+   249   876x      private function context(): Context
    250             {
+   251   876x          $process = (int) getmypid();
    252
+   253   876x          if ($this->context instanceof Context && $this->process === $process) {
+   254   866x              return $this->context;
    255                 }
    256
+   257   876x          self::shed();
    258
+   259   876x          if (!$this->context instanceof Context) {
+   260   876x              if (!self::$live instanceof WeakMap) {
+   261     2x                  self::$live = new WeakMap();
+   262     2x                  register_shutdown_function(self::release(...));
    263                     }
    264
+   265   876x              self::$live[$this] = true;
    266                 }
    267
+   268   876x          $inherited = array_keys($this->masks);
+   269   876x          $this->context = null;
+   270   876x          $this->watchers = [];
+   271   876x          $context = new Context();
+   272   876x          $this->context = $context;
+   273   876x          $this->process = $process;
    274
+   275   876x          foreach ($inherited as $id) {
+   276     7x              $events = $this->events($id);
+   277     7x              unset($this->masks[$id], $this->lingering[$id]);
    278
+   279     7x              if ($events === 0) {
+   280     2x                  unset($this->streams[$id]);
+   281     5x              } elseif (is_resource($this->streams[$id])) {
+   282     5x                  $this->watchers[$id] = $context->add(new StreamPollHandle($this->streams[$id]), $this->interests[$events], $id);
+   283     5x                  $this->masks[$id] = $events;
    284                     }
    285                 }
    286
+   287   876x          return $context;
    288             }
    289
    290             /** @param resource $stream */
+   291     1x      private function ask(mixed $stream): bool
    292             {
+   293     1x          $this->context();
+   294     1x          $asking = $this->asking ??= new Context();
+   295     1x          $watcher = $asking->add(new StreamPollHandle($stream), $this->interests[1]);
    296
    297                 try {
+   298     1x              return $asking->wait($this->zero) !== [];
    299                 } finally {
+   300     1x              $watcher->remove();
    301                 }
    302             }
    303
    304             /**
    305              * @param resource $stream
    306              * @param int<1, 2> $bit
    307              */
+   308   875x      private function widen(mixed $stream, int $id, int $bit): void
    309             {
+   310   875x          $context = $this->context();
+   311   875x          $watcher = $this->watchers[$id] ?? null;
    312
+   313   875x          if (!$watcher instanceof Watcher) {
+   314   875x              $this->add($context, $stream, $id, $bit);
    315
+   316   875x              return;
    317                 }
    318
+   319   112x          $watcher->modifyEvents($this->interests[3]);
+   320   112x          $this->masks[$id] = 3;
    321             }
    322
+   323   807x      private function settle(): void
    324             {
+   325   807x          $checked = false;
    326
+   327   807x          foreach ($this->lingering as $id => $_) {
+   328   807x              $events = $this->events($id);
    329
+   330   807x              if ($events === ($this->masks[$id] ?? $events)) {
+   331   491x                  if ($events === 0) {
+   332     1x                      unset($this->streams[$id], $this->unpolled[$id]);
    333                         }
    334
+   335   491x                  continue;
    336                     }
    337
+   338   802x              if (!$checked) {
+   339   802x                  $checked = true;
+   340   802x                  $this->context();
    341                     }
    342
+   343   802x              $this->arm($id, $events);
    344                 }
    345
+   346   807x          $this->lingering = [];
    347             }
    348
    349             /**
    350              * @param resource $stream
    351              * @param int<1, 3> $events
    352              */
+   353   875x      private function add(Context $context, mixed $stream, int $id, int $events): void
    354             {
+   355   875x          if ($this->foresees && self::regular($stream)) {
+   356     5x              $this->unpolled[$id] = true;
+   357     5x              $this->streams[$id] = $stream;
    358
+   359     5x              return;
    360                 }
    361
    362                 try {
+   363   871x              $this->watchers[$id] = @$context->add(new StreamPollHandle($stream), $this->interests[$events], $id);
+   364   862x              $this->masks[$id] = $events;
+   365    17x          } catch (InvalidHandleException) {
+   366     6x              throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
+   367    11x          } catch (FailedHandleAddException $failure) {
+   368    11x              if (!self::unpollable($stream)) {
+   369     1x                  throw $failure;
    370                     }
    371
+   372    10x              $this->unpolled[$id] = true;
    373                 }
    374
+   375   871x          $this->streams[$id] = $stream;
    376             }
    377
    378             /** @param int<0, 3> $events */
+   379   802x      private function arm(int $id, int $events): void
    380             {
+   381   802x          $watcher = $this->watchers[$id] ?? null;
    382
+   383   802x          if ($watcher instanceof Watcher && $watcher->isActive()) {
+   384   521x              if ($events === 0) {
+   385   510x                  $watcher->remove();
    386                     } else {
+   387   105x                  $watcher->modifyEvents($this->interests[$events]);
    388                     }
    389                 }
    390
+   391   802x          if ($events === 0) {
+   392   799x              unset($this->streams[$id], $this->watchers[$id], $this->masks[$id], $this->unpolled[$id]);
    393                 } else {
+   394   105x              $this->masks[$id] = $events;
    395                 }
    396             }
    397
    398             /** @return int<0, 3> */
+   399   812x      private function events(int $id): int
    400             {
+   401   812x          return (isset($this->waiters[$id]) ? 1 : 0) | (isset($this->waiters[-$id]) ? 2 : 0);
    402             }
    403
+   404     1x      private function forget(): void
    405             {
+   406     1x          foreach ($this->streams as $id => $stream) {
+   407     1x              if (!is_resource($stream)) {
+   408     1x                  $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
+   409     1x                  unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->watchers[$id], $this->masks[$id]);
    410                     }
    411                 }
    412             }
    413
+   414     3x      private static function release(): void
    415             {
+   416     3x          $process = (int) getmypid();
    417
+   418     3x          foreach (self::$live ?? [] as $driver => $_) {
+   419     3x              if ($driver->process !== $process) {
+   420     3x                  $driver->asking = null;
+   421     3x                  $driver->context = null;
+   422     3x                  $driver->watchers = [];
+   423     3x                  $driver->masks = [];
+   424     3x                  $driver->lingering = [];
    425                     }
    426                 }
    427             }
    428
    429             /** @param resource $stream */
+   430    43x      private static function regular(mixed $stream): bool
    431             {
+   432    43x          return isset(self::FILES[stream_get_meta_data($stream)['stream_type']]) && ((fstat($stream)['mode'] ?? 0) & 0o170000) === 0o100000;
    433             }
    434
    435             /** @param resource $stream */
+   436    11x      private static function unpollable(mixed $stream): bool
    437             {
+   438    11x          $stat = fstat($stream);
    439
+   440    11x          return $stat !== false && isset(self::UNPOLLABLE[$stat['mode'] & 0o170000]);
    441             }
    442
    443             /** @param resource $stream */
+   444   787x      private static function fill(mixed $stream): void
    445             {
+   446   787x          $meta = stream_get_meta_data($stream);
    447
+   448   787x          if (!isset($meta['crypto']) || $meta['unread_bytes'] > 0) {
+   449   785x              return;
    450                 }
    451
+   452    25x          $read = [$stream];
+   453    25x          $write = null;
+   454    25x          $except = null;
+   455    25x          @stream_select($read, $write, $except, 0);
    456             }
    457
+   458   108x      private static function idle(?int $nanoseconds): void
    459             {
+   460   108x          if ($nanoseconds !== null && $nanoseconds > 0) {
+   461    77x              time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    462                 }
    463             }
    464         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
