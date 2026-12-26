[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `PollDriver.php`

# `packages/async/src/Internal/PollDriver.php`

**100.0%** of lines covered: 157 of 157.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/async/src/Internal/PollDriver.php) at `2b67f72`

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
+    69    95x      public function __construct(string $family = PHP_OS_FAMILY)
     70             {
+    71    95x          $this->zero = Duration::fromNanoseconds(0);
+    72    95x          $this->bound = Duration::fromNanoseconds(self::BOUND);
+    73    95x          $this->foresees = $family !== 'Linux';
     74             }
     75
     76             #[Override]
+    77    90x      public function watch(mixed $stream, bool $write, object $waiter): void
     78             {
+    79    90x          if (!isset(self::STREAMS[get_debug_type($stream)])) {
+    80    10x              throw new InvalidOption('stream', sprintf('must be an open stream resource, not %s; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()', get_debug_type($stream)));
     81                 }
     82
+    83    88x          $id = (int) $stream;
+    84    88x          $bit = $write ? 2 : 1;
     85
+    86    88x          if ((($this->masks[$id] ?? 0) & $bit) === 0 && !isset($this->unpolled[$id])) {
+    87    88x              $this->widen($stream, $id, $bit);
     88                 }
     89
+    90    88x          if (!$write && !isset($this->unpolled[$id])) {
+    91    55x              self::fill($stream);
     92                 }
     93
+    94    88x          $this->waiters[$write ? -$id : $id][++$this->armed] = $waiter;
+    95    88x          ++$this->watching;
     96             }
     97
     98             #[Override]
+    99    17x      public function unwatch(mixed $stream, bool $write, object $waiter): void
    100             {
+   101    17x          $id = (int) $stream;
+   102    17x          $key = $write ? -$id : $id;
+   103    17x          $armed = array_search($waiter, $this->waiters[$key] ?? [], true);
    104
+   105    17x          if ($armed === false) {
+   106     6x              return;
    107                 }
    108
+   109    13x          unset($this->waiters[$key][$armed]);
+   110    13x          --$this->watching;
    111
+   112    13x          if ($this->waiters[$key] !== []) {
+   113     2x              return;
    114                 }
    115
+   116    13x          unset($this->waiters[$key]);
+   117    13x          $this->lingering[$id] = true;
    118             }
    119
    120             #[Override]
+   121    60x      public function watching(): int
    122             {
+   123    60x          if ($this->lingering !== []) {
+   124    24x              $this->settle();
    125                 }
    126
+   127    60x          return $this->watching;
    128             }
    129
    130             #[Override]
+   131    89x      public function wait(?int $nanoseconds): array
    132             {
+   133    89x          if ($this->lingering !== []) {
+   134     7x              $this->settle();
    135                 }
    136
+   137    89x          if ($this->streams === []) {
+   138    16x              self::idle($nanoseconds);
    139
+   140    16x              return [];
    141                 }
    142
+   143    85x          $context = $this->context();
    144
+   145    85x          if ($this->unpolled !== [] || $nanoseconds === 0) {
+   146    73x              $timeout = $this->zero;
+   147    16x          } elseif ($nanoseconds === null) {
+   148     4x              $timeout = $this->bound;
    149                 } else {
+   150    12x              $timeout = Duration::fromNanoseconds($nanoseconds < self::LONGEST ? $nanoseconds : self::LONGEST);
    151                 }
    152
    153                 try {
+   154    85x              $watchers = $context->wait($timeout);
+   155     3x          } catch (FailedPollWaitException $failure) {
+   156     3x              if ($failure->getCode() !== FailedPollWaitException::ERROR_INTERRUPTED) {
+   157     1x                  throw $failure;
    158                     }
    159
+   160     3x              return [];
    161                 }
    162
+   163    82x          $waiters = [];
    164
+   165    82x          foreach ($watchers as $watcher) {
    166                     /** @var int $id */
+   167    64x              $id = $watcher->getData();
    168
+   169    64x              if (isset($this->waiters[$id], $this->waiters[-$id])) {
+   170     5x                  $write = $watcher->hasTriggered(Event::Write);
+   171     5x                  $read = !$write || $watcher->hasTriggered(Event::Read);
    172                     } else {
+   173    60x                  $read = isset($this->waiters[$id]);
+   174    60x                  $write = !$read;
    175                     }
    176
+   177    64x              if ($read) {
+   178    41x                  $waiters += $this->waiters[$id];
+   179    41x                  unset($this->waiters[$id]);
    180                     }
    181
+   182    64x              if ($write) {
+   183    27x                  $waiters += $this->waiters[-$id] ?? [];
+   184    27x                  unset($this->waiters[-$id]);
    185                     }
    186
+   187    64x              $this->lingering[$id] = true;
    188                 }
    189
+   190    82x          foreach ($this->unpolled as $id => $_) {
+   191    14x              if (is_resource($this->streams[$id])) {
+   192    12x                  $waiters += ($this->waiters[$id] ?? []) + ($this->waiters[-$id] ?? []);
    193                     } else {
+   194     2x                  $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
    195                     }
    196
+   197    14x              unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->unpolled[$id]);
    198                 }
    199
+   200    82x          if ($waiters === []) {
+   201    15x              if ($timeout === $this->bound) {
+   202     1x                  $this->forget();
    203                     }
    204
+   205    15x              return [];
    206                 }
    207
+   208    76x          $this->watching -= count($waiters);
+   209    76x          ksort($waiters);
    210
+   211    76x          return array_values($waiters);
    212             }
    213
+   214    88x      private function context(): Context
    215             {
+   216    88x          $process = (int) getmypid();
    217
+   218    88x          if ($this->context instanceof Context && $this->process === $process) {
+   219    84x              return $this->context;
    220                 }
    221
+   222    88x          if (!$this->context instanceof Context) {
+   223    88x              if (!self::$live instanceof WeakMap) {
+   224     1x                  self::$live = new WeakMap();
+   225     1x                  register_shutdown_function(self::release(...));
    226                     }
    227
+   228    88x              self::$live[$this] = true;
    229                 }
    230
+   231    88x          $inherited = array_keys($this->watchers);
+   232    88x          $this->context = null;
+   233    88x          $this->watchers = [];
+   234    88x          $context = new Context();
+   235    88x          $this->context = $context;
+   236    88x          $this->process = $process;
    237
+   238    88x          foreach ($inherited as $id) {
+   239     5x              $events = $this->events($id);
+   240     5x              unset($this->masks[$id], $this->lingering[$id]);
    241
+   242     5x              if ($events === 0) {
+   243     2x                  unset($this->streams[$id]);
+   244     3x              } elseif (is_resource($this->streams[$id])) {
+   245     3x                  $this->watchers[$id] = $context->add(new StreamPollHandle($this->streams[$id]), self::EVENTS[$events], $id);
+   246     3x                  $this->masks[$id] = $events;
    247                     }
    248                 }
    249
+   250    88x          return $context;
    251             }
    252
    253             /**
    254              * @param resource $stream
    255              * @param int<1, 2> $bit
    256              */
+   257    88x      private function widen(mixed $stream, int $id, int $bit): void
    258             {
+   259    88x          $context = $this->context();
+   260    88x          $watcher = $this->watchers[$id] ?? null;
    261
+   262    88x          if (!$watcher instanceof Watcher) {
+   263    88x              $this->add($context, $stream, $id, $bit);
    264
+   265    88x              return;
    266                 }
    267
+   268    10x          $watcher->modifyEvents(self::EVENTS[3]);
+   269    10x          $this->masks[$id] = 3;
    270             }
    271
+   272    30x      private function settle(): void
    273             {
+   274    30x          $checked = false;
    275
+   276    30x          foreach ($this->lingering as $id => $_) {
+   277    30x              $events = $this->events($id);
    278
+   279    30x              if ($events === ($this->masks[$id] ?? $events)) {
+   280     6x                  if ($events === 0) {
+   281     1x                      unset($this->streams[$id], $this->unpolled[$id]);
    282                         }
    283
+   284     6x                  continue;
    285                     }
    286
+   287    25x              if (!$checked) {
+   288    25x                  $checked = true;
+   289    25x                  $this->context();
    290                     }
    291
+   292    25x              $this->arm($id, $events);
    293                 }
    294
+   295    30x          $this->lingering = [];
    296             }
    297
    298             /**
    299              * @param resource $stream
    300              * @param int<1, 3> $events
    301              */
+   302    88x      private function add(Context $context, mixed $stream, int $id, int $events): void
    303             {
+   304    88x          if ($this->foresees && self::regular($stream)) {
+   305     5x              $this->unpolled[$id] = true;
+   306     5x              $this->streams[$id] = $stream;
    307
+   308     5x              return;
    309                 }
    310
    311                 try {
+   312    84x              $this->watchers[$id] = @$context->add(new StreamPollHandle($stream), self::EVENTS[$events], $id);
+   313    75x              $this->masks[$id] = $events;
+   314    17x          } catch (InvalidHandleException) {
+   315     6x              throw new InvalidOption('stream', 'cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
+   316    11x          } catch (FailedHandleAddException $failure) {
+   317    11x              if (!self::unpollable($stream)) {
+   318     1x                  throw $failure;
    319                     }
    320
+   321    10x              $this->unpolled[$id] = true;
    322                 }
    323
+   324    84x          $this->streams[$id] = $stream;
    325             }
    326
    327             /** @param int<0, 3> $events */
+   328    25x      private function arm(int $id, int $events): void
    329             {
+   330    25x          $watcher = $this->watchers[$id] ?? null;
    331
+   332    25x          if ($watcher instanceof Watcher && $watcher->isActive()) {
+   333    22x              if ($events === 0) {
+   334    19x                  $watcher->remove();
    335                     } else {
+   336     7x                  $watcher->modifyEvents(self::EVENTS[$events]);
    337                     }
    338                 }
    339
+   340    25x          if ($events === 0) {
+   341    22x              unset($this->streams[$id], $this->watchers[$id], $this->masks[$id], $this->unpolled[$id]);
    342                 } else {
+   343     7x              $this->masks[$id] = $events;
    344                 }
    345             }
    346
    347             /** @return int<0, 3> */
+   348    34x      private function events(int $id): int
    349             {
+   350    34x          return (isset($this->waiters[$id]) ? 1 : 0) | (isset($this->waiters[-$id]) ? 2 : 0);
    351             }
    352
+   353     1x      private function forget(): void
    354             {
+   355     1x          foreach ($this->streams as $id => $stream) {
+   356     1x              if (!is_resource($stream)) {
+   357     1x                  $this->watching -= count($this->waiters[$id] ?? []) + count($this->waiters[-$id] ?? []);
+   358     1x                  unset($this->waiters[$id], $this->waiters[-$id], $this->streams[$id], $this->watchers[$id], $this->masks[$id]);
    359                     }
    360                 }
    361             }
    362
+   363     2x      private static function release(): void
    364             {
+   365     2x          $process = (int) getmypid();
    366
+   367     2x          foreach (self::$live ?? [] as $driver => $_) {
+   368     2x              if ($driver->process !== $process) {
+   369     2x                  $driver->context = null;
+   370     2x                  $driver->watchers = [];
+   371     2x                  $driver->masks = [];
+   372     2x                  $driver->lingering = [];
    373                     }
    374                 }
    375             }
    376
    377             /** @param resource $stream */
+   378    34x      private static function regular(mixed $stream): bool
    379             {
+   380    34x          return isset(self::FILES[stream_get_meta_data($stream)['stream_type']]) && ((fstat($stream)['mode'] ?? 0) & 0o170000) === 0o100000;
    381             }
    382
    383             /** @param resource $stream */
+   384    11x      private static function unpollable(mixed $stream): bool
    385             {
+   386    11x          $stat = fstat($stream);
    387
+   388    11x          return $stat !== false && isset(self::UNPOLLABLE[$stat['mode'] & 0o170000]);
    389             }
    390
    391             /** @param resource $stream */
+   392    55x      private static function fill(mixed $stream): void
    393             {
+   394    55x          $meta = stream_get_meta_data($stream);
    395
+   396    55x          if (!isset($meta['crypto']) || $meta['unread_bytes'] > 0) {
+   397    55x              return;
    398                 }
    399
+   400     2x          $read = [$stream];
+   401     2x          $write = null;
+   402     2x          $except = null;
+   403     2x          @stream_select($read, $write, $except, 0);
    404             }
    405
+   406    16x      private static function idle(?int $nanoseconds): void
    407             {
+   408    16x          if ($nanoseconds !== null && $nanoseconds > 0) {
+   409     2x              time_nanosleep(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    410                 }
    411             }
    412         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
