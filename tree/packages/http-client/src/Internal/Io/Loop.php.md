[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Loop.php`

# `packages/http-client/src/Internal/Io/Loop.php`

**100.0%** of lines covered: 143 of 143.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-client/src/Internal/Io/Loop.php) at `715b950`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Io;
      6
      7         use Closure;
      8         use Fiber;
      9         use FiberError;
     10         use LogicException;
     11         use Override;
     12         use PsrComponents\Clock\Scheduler;
     13         use PsrComponents\Clock\Waiting;
     14         use PsrComponents\Http\Client\Internal\Abandoned;
     15         use PsrComponents\Http\Client\NetworkFailure;
     16         use Throwable;
     17         use WeakMap;
     18
     19         /**
     20          * @internal
     21          */
     22         final class Loop implements Scheduler
     23         {
     24             private const int SPARE = 32;
     25
     26             private static ?self $active = null;
     27
     28             /**
     29              * @psalm-var list<Fiber>
     30              * @phpstan-var list<Fiber<mixed, mixed, mixed, mixed>>
     31              */
     32             private static array $spare = [];
     33
     34             /** @var array<int, Task> */
     35             private array $tasks = [];
     36
     37             /**
     38              * @psalm-var array<int, array{Fiber, resource|closed-resource, bool, Deadline}>
     39              * @phpstan-var array<int, array{Fiber<mixed, mixed, mixed, mixed>, resource|closed-resource, bool, Deadline}>
     40              */
     41             private array $waiting = [];
     42
     43             /**
     44              * @psalm-var array<int, array{Fiber, int}>
     45              * @phpstan-var array<int, array{Fiber<mixed, mixed, mixed, mixed>, int}>
     46              */
     47             private array $timers = [];
     48
     49             /**
     50              * @psalm-var array<int, array{Fiber, ?Deadline}>
     51              * @phpstan-var array<int, array{Fiber<mixed, mixed, mixed, mixed>, ?Deadline}>
     52              */
     53             private array $parked = [];
     54
     55             /**
     56              * @psalm-var array<int, Fiber>
     57              * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
     58              */
     59             private array $ready = [];
     60
     61             /** @var array<int, true> */
     62             private array $cancelled = [];
     63
     64             /**
     65              * @psalm-var WeakMap<Fiber, true>
     66              * @phpstan-var WeakMap<Fiber<mixed, mixed, mixed, mixed>, true>
     67              */
     68             private WeakMap $fibers;
     69
+    70  1023x      public function __construct(private readonly Poller $poller = new SelectPoller())
     71             {
+    72  1023x          $this->fibers = new WeakMap();
     73             }
     74
+    75   637x      public static function active(): ?self
     76             {
+    77   637x          return self::$active;
     78             }
     79
+    80   904x      public static function running(): self
     81             {
+    82   904x          return self::$active ?? throw new LogicException('A loop wait runs only inside Loop::run().');
     83             }
     84
     85             /**
     86              * @template T
     87              * @param Closure(): T $task
     88              * @return T
     89              */
+    90   985x      public function run(Closure $task): mixed
     91             {
+    92   985x          return Waiting::within($this, fn(): mixed => $this->drive($task));
     93             }
     94
     95             /**
     96              * @template T
     97              * @param Closure(): T $task
     98              * @return T
     99              */
+   100   985x      private function drive(Closure $task): mixed
    101             {
+   102   985x          $previous = self::$active;
+   103   985x          self::$active = $this;
    104
    105                 try {
+   106   985x              $main = $this->spawn($task);
    107
+   108   971x              while (!$main->done) {
+   109   924x                  $this->tick();
    110                     }
    111
    112                     /** @var T $result */
+   113   857x              $result = $main->result;
    114
+   115   857x              return $result;
+   116   183x          } catch (Throwable $error) {
+   117   183x              $this->abandonAll();
    118
+   119   183x              throw $error;
    120                 } finally {
+   121   985x              self::$active = $previous;
    122                 }
    123             }
    124
+   125   985x      public function spawn(Closure $task): Task
    126             {
+   127   985x          $fiber = array_pop(self::$spare);
+   128   985x          $fiber = $fiber instanceof Fiber && $fiber->isSuspended() ? $fiber : self::worker();
+   129   985x          $spawned = new Task($fiber, $task);
+   130   985x          $this->fibers[$fiber] = true;
+   131   985x          $this->tasks[spl_object_id($fiber)] = $spawned;
+   132   985x          $this->step($fiber, $fiber->isStarted() ? static fn(): mixed => $fiber->resume($spawned) : static fn(): mixed => $fiber->start($spawned));
    133
+   134   977x          return $spawned;
    135             }
    136
    137             /**
    138              * @psalm-param Fiber $fiber
    139              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    140              */
    141             #[Override]
+   142     7x      public function owns(Fiber $fiber): bool
    143             {
+   144     7x          return isset($this->fibers[$fiber]);
    145             }
    146
    147             /** @param resource $socket */
+   148   853x      public function readable($socket, Deadline $deadline): void
    149             {
+   150   853x          $this->await($socket, false, $deadline);
    151             }
    152
    153             /** @param resource $socket */
+   154   502x      public function writable($socket, Deadline $deadline): void
    155             {
+   156   502x          $this->await($socket, true, $deadline);
    157             }
    158
    159             #[Override]
+   160   108x      public function sleep(float|int $seconds): void
    161             {
+   162   108x          $fiber = self::current();
+   163   107x          $this->timers[spl_object_id($fiber)] = [$fiber, hrtime(true) + (int) round(max(0.0, (float) $seconds) * 1e9)];
+   164   107x          Fiber::suspend();
    165             }
    166
+   167   194x      public function share(): void
    168             {
+   169   194x          $fiber = Fiber::getCurrent();
    170
+   171   194x          if ($fiber instanceof Fiber && count($this->tasks) > 1 && isset($this->tasks[spl_object_id($fiber)])) {
+   172    24x              $this->ready[spl_object_id($fiber)] = $fiber;
+   173    24x              Fiber::suspend();
    174                 }
    175             }
    176
    177             #[Override]
+   178    14x      public function pass(): void
    179             {
+   180    14x          $fiber = self::current();
+   181    13x          $this->ready[spl_object_id($fiber)] = $fiber;
+   182    13x          Fiber::suspend();
    183             }
    184
+   185   128x      public function park(?Deadline $deadline = null): bool
    186             {
+   187   128x          $fiber = self::current();
+   188   127x          $this->parked[spl_object_id($fiber)] = [$fiber, $deadline];
    189
+   190   127x          return Fiber::suspend() === true;
    191             }
    192
    193             /**
    194              * @psalm-param Fiber $fiber
    195              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    196              */
+   197    31x      public function cancel(Fiber $fiber): void
    198             {
+   199    31x          $id = spl_object_id($fiber);
+   200    31x          unset($this->waiting[$id], $this->timers[$id], $this->parked[$id], $this->ready[$id], $this->tasks[$id]);
+   201    31x          $this->cancelled[$id] = true;
    202             }
    203
    204             /**
    205              * @psalm-param Fiber $fiber
    206              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    207              */
+   208   141x      public function wake(Fiber $fiber): void
    209             {
+   210   141x          $id = spl_object_id($fiber);
    211
+   212   141x          if (isset($this->parked[$id])) {
+   213   116x              unset($this->parked[$id]);
+   214   116x              $this->ready[$id] = $fiber;
    215                 }
    216             }
    217
    218             /**
    219              * @psalm-param Fiber $fiber
    220              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    221              */
+   222    10x      public function interrupt(Fiber $fiber): void
    223             {
+   224    10x          $id = spl_object_id($fiber);
    225
+   226    10x          if (isset($this->waiting[$id])) {
+   227    10x              unset($this->waiting[$id]);
+   228    10x              $this->ready[$id] = $fiber;
    229                 }
    230             }
    231
    232             /**
    233              * @psalm-return Fiber
    234              * @phpstan-return Fiber<mixed, mixed, mixed, mixed>
    235              */
+   236   932x      private static function current(): Fiber
    237             {
+   238   932x          return Fiber::getCurrent() ?? throw new LogicException('A loop wait runs only inside Loop::run().');
    239             }
    240
    241             /** @param resource $socket */
+   242   890x      private function await($socket, bool $write, Deadline $deadline): void
    243             {
+   244   890x          $fiber = self::current();
+   245   890x          $this->waiting[spl_object_id($fiber)] = [$fiber, $socket, $write, $deadline];
    246
+   247   890x          if (Fiber::suspend() !== true) {
+   248    74x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    249                 }
    250             }
    251
+   252   924x      private function tick(): void
    253             {
+   254   924x          $read = [];
+   255   924x          $write = [];
+   256   924x          $timeout = $this->ready === [] ? null : 0.0;
    257
+   258   924x          foreach ($this->waiting as $id => [$fiber, $socket, $forWrite, $deadline]) {
+   259   889x              if (!\is_resource($socket)) {
+   260     1x                  unset($this->waiting[$id]);
+   261     1x                  $this->ready[$id] = $fiber;
+   262     1x                  $timeout = 0.0;
    263
+   264     1x                  continue;
    265                     }
    266
+   267   889x              $forWrite ? $write[] = $socket : $read[] = $socket;
+   268   889x              $timeout = self::sooner($timeout, $deadline->remaining());
    269                 }
    270
+   271   924x          $now = hrtime(true);
    272
+   273   924x          foreach ($this->timers as [, $due]) {
+   274   103x              $timeout = self::sooner($timeout, (float) max(0, $due - $now) / 1e9);
    275                 }
    276
+   277   924x          foreach ($this->parked as [, $deadline]) {
+   278   122x              if ($deadline instanceof Deadline) {
+   279    88x                  $timeout = self::sooner($timeout, $deadline->remaining());
    280                     }
    281                 }
    282
+   283   924x          if ($read === [] && $write === []) {
+   284   160x              if ($timeout === null) {
+   285     1x                  throw new LogicException('A Fiber is parked on the loop with nothing left to wake it.');
    286                     }
    287
+   288   159x              if ($timeout > 0.0) {
+   289    64x                  usleep((int) ceil($timeout * 1e6));
    290                     }
    291
+   292   159x              $readable = [];
+   293   159x              $writable = [];
    294                 } else {
+   295   889x              [$readable, $writable] = $this->poller->wait($read, $write, $timeout);
    296                 }
    297
+   298   923x          $resume = [];
    299
+   300   923x          foreach ($this->waiting as $id => [$fiber, $socket, $forWrite, $deadline]) {
+   301   889x              $ready = in_array($socket, $forWrite ? $writable : $readable, true);
    302
+   303   889x              if ($ready || $deadline->passed()) {
+   304   887x                  unset($this->waiting[$id]);
+   305   887x                  $resume[] = [$fiber, $ready];
    306                     }
    307                 }
    308
+   309   923x          $now = hrtime(true);
    310
+   311   923x          foreach ($this->timers as $id => [$fiber, $due]) {
+   312   103x              if ($due <= $now) {
+   313   101x                  unset($this->timers[$id]);
+   314   101x                  $resume[] = [$fiber, true];
    315                     }
    316                 }
    317
+   318   923x          foreach ($this->parked as $id => [$fiber, $deadline]) {
+   319   121x              if ($deadline instanceof Deadline && $deadline->passed()) {
+   320    32x                  unset($this->parked[$id]);
+   321    32x                  $resume[] = [$fiber, false];
    322                     }
    323                 }
    324
+   325   923x          foreach ($this->ready as $fiber) {
+   326   131x              $resume[] = [$fiber, true];
    327                 }
    328
+   329   923x          $this->ready = [];
+   330   923x          $this->cancelled = [];
    331
+   332   923x          foreach ($resume as [$fiber, $value]) {
+   333   923x              if (isset($this->cancelled[spl_object_id($fiber)])) {
+   334     1x                  continue;
    335                     }
    336
+   337   923x              $this->step($fiber, static fn(): mixed => $fiber->resume($value));
    338                 }
    339             }
    340
    341             /**
    342              * @psalm-param Fiber $fiber
    343              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    344              * @param Closure(): mixed $go
    345              */
+   346   985x      private function step(Fiber $fiber, Closure $go): void
    347             {
+   348   985x          if ($go() === Signal::Finished) {
+   349   864x              $this->retire($fiber);
    350
+   351   864x              return;
    352                 }
    353
+   354   933x          if (!$fiber->isSuspended()) {
+   355     2x              return;
    356                 }
    357
+   358   933x          $id = spl_object_id($fiber);
    359
+   360   933x          if (isset($this->waiting[$id]) || isset($this->timers[$id]) || isset($this->parked[$id]) || isset($this->ready[$id])) {
+   361   929x              return;
    362                 }
    363
+   364     7x          throw new ForeignSuspension($fiber);
    365             }
    366
    367             /**
    368              * @psalm-return Fiber
    369              * @phpstan-return Fiber<mixed, mixed, mixed, mixed>
    370              */
+   371   985x      private static function worker(): Fiber
    372             {
+   373   188x          return new Fiber(static function (Task $task): void {
    374                     for (;;) {
+   375   985x                  $task->run();
+   376   865x                  unset($task);
    377
    378                         try {
+   379   927x                      $task = self::next(Fiber::suspend(Signal::Finished));
+   380    18x                  } catch (FiberError) {
+   381   985x                      return;
    382                         }
    383                     }
+   384   188x          });
    385             }
    386
+   387   908x      private static function next(mixed $resumed): Task
    388             {
+   389   908x          return $resumed instanceof Task ? $resumed : throw new LogicException('A Fiber the loop keeps for reuse was resumed from outside the loop. Do not resume a Fiber taken from Fiber::getCurrent() inside a request.');
    390             }
    391
    392             /**
    393              * @psalm-param Fiber $fiber
    394              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    395              */
+   396   864x      private function retire(Fiber $fiber): void
    397             {
+   398   864x          unset($this->tasks[spl_object_id($fiber)], $this->fibers[$fiber]);
    399
+   400   864x          if (count(self::$spare) < self::SPARE) {
+   401   864x              self::$spare[] = $fiber;
    402                 }
    403             }
    404
+   405   183x      private function abandonAll(): void
    406             {
+   407   183x          $this->tasks = [];
    408
+   409   183x          for ($round = 0; $round < 8; ++$round) {
+   410   183x              $fibers = [];
    411
+   412   183x              foreach ([...$this->waiting, ...$this->timers, ...$this->parked] as [$fiber]) {
+   413     9x                  $fibers[] = $fiber;
    414                     }
    415
+   416   183x              $fibers = [...$fibers, ...array_values($this->ready)];
    417
+   418   183x              if ($fibers === []) {
+   419   182x                  return;
    420                     }
    421
+   422     9x              $this->waiting = [];
+   423     9x              $this->timers = [];
+   424     9x              $this->parked = [];
+   425     9x              $this->ready = [];
    426
+   427     9x              foreach ($fibers as $fiber) {
    428                         try {
+   429     9x                      $fiber->throw(new Abandoned('The loop stopped.'));
+   430     6x                  } catch (Throwable) {
    431                         }
    432                     }
    433                 }
    434
+   435     1x          $this->waiting = [];
+   436     1x          $this->timers = [];
+   437     1x          $this->parked = [];
+   438     1x          $this->ready = [];
+   439     1x          $this->tasks = [];
    440             }
    441
+   442   913x      private static function sooner(?float $timeout, float $seconds): float
    443             {
+   444   913x          return $timeout === null ? $seconds : min($timeout, $seconds);
    445             }
    446         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
