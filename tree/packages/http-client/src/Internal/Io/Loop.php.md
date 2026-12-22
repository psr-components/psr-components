[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Loop.php`

# `packages/http-client/src/Internal/Io/Loop.php`

**100.0%** of lines covered: 143 of 143.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Io/Loop.php) at `9babd60`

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
+    70   900x      public function __construct(private readonly Poller $poller = new SelectPoller())
     71             {
+    72   900x          $this->fibers = new WeakMap();
     73             }
     74
+    75   619x      public static function active(): ?self
     76             {
+    77   619x          return self::$active;
     78             }
     79
+    80   791x      public static function running(): self
     81             {
+    82   791x          return self::$active ?? throw new LogicException('A loop wait runs only inside Loop::run().');
     83             }
     84
     85             /**
     86              * @template T
     87              * @param Closure(): T $task
     88              * @return T
     89              */
+    90   862x      public function run(Closure $task): mixed
     91             {
+    92   862x          return Waiting::within($this, fn(): mixed => $this->drive($task));
     93             }
     94
     95             /**
     96              * @template T
     97              * @param Closure(): T $task
     98              * @return T
     99              */
+   100   862x      private function drive(Closure $task): mixed
    101             {
+   102   862x          $previous = self::$active;
+   103   862x          self::$active = $this;
    104
    105                 try {
+   106   862x              $main = $this->spawn($task);
    107
+   108   848x              while (!$main->done) {
+   109   811x                  $this->tick();
    110                     }
    111
    112                     /** @var T $result */
+   113   742x              $result = $main->result;
    114
+   115   742x              return $result;
+   116   173x          } catch (Throwable $error) {
+   117   173x              $this->abandonAll();
    118
+   119   173x              throw $error;
    120                 } finally {
+   121   862x              self::$active = $previous;
    122                 }
    123             }
    124
+   125   862x      public function spawn(Closure $task): Task
    126             {
+   127   862x          $fiber = array_pop(self::$spare);
+   128   862x          $fiber = $fiber instanceof Fiber && $fiber->isSuspended() ? $fiber : self::worker();
+   129   862x          $spawned = new Task($fiber, $task);
+   130   862x          $this->fibers[$fiber] = true;
+   131   862x          $this->tasks[spl_object_id($fiber)] = $spawned;
+   132   862x          $this->step($fiber, $fiber->isStarted() ? static fn(): mixed => $fiber->resume($spawned) : static fn(): mixed => $fiber->start($spawned));
    133
+   134   854x          return $spawned;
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
+   148   743x      public function readable($socket, Deadline $deadline): void
    149             {
+   150   743x          $this->await($socket, false, $deadline);
    151             }
    152
    153             /** @param resource $socket */
+   154   498x      public function writable($socket, Deadline $deadline): void
    155             {
+   156   498x          $this->await($socket, true, $deadline);
    157             }
    158
    159             #[Override]
+   160    79x      public function sleep(float|int $seconds): void
    161             {
+   162    79x          $fiber = self::current();
+   163    78x          $this->timers[spl_object_id($fiber)] = [$fiber, hrtime(true) + (int) round(max(0.0, (float) $seconds) * 1e9)];
+   164    78x          Fiber::suspend();
    165             }
    166
+   167   191x      public function share(): void
    168             {
+   169   191x          $fiber = Fiber::getCurrent();
    170
+   171   191x          if ($fiber instanceof Fiber && count($this->tasks) > 1 && isset($this->tasks[spl_object_id($fiber)])) {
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
+   185   116x      public function park(?Deadline $deadline = null): bool
    186             {
+   187   116x          $fiber = self::current();
+   188   115x          $this->parked[spl_object_id($fiber)] = [$fiber, $deadline];
    189
+   190   115x          return Fiber::suspend() === true;
    191             }
    192
    193             /**
    194              * @psalm-param Fiber $fiber
    195              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    196              */
+   197    18x      public function cancel(Fiber $fiber): void
    198             {
+   199    18x          $id = spl_object_id($fiber);
+   200    18x          unset($this->waiting[$id], $this->timers[$id], $this->parked[$id], $this->ready[$id], $this->tasks[$id]);
+   201    18x          $this->cancelled[$id] = true;
    202             }
    203
    204             /**
    205              * @psalm-param Fiber $fiber
    206              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    207              */
+   208   131x      public function wake(Fiber $fiber): void
    209             {
+   210   131x          $id = spl_object_id($fiber);
    211
+   212   131x          if (isset($this->parked[$id])) {
+   213   104x              unset($this->parked[$id]);
+   214   104x              $this->ready[$id] = $fiber;
    215                 }
    216             }
    217
    218             /**
    219              * @psalm-param Fiber $fiber
    220              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    221              */
+   222     7x      public function interrupt(Fiber $fiber): void
    223             {
+   224     7x          $id = spl_object_id($fiber);
    225
+   226     7x          if (isset($this->waiting[$id])) {
+   227     7x              unset($this->waiting[$id]);
+   228     7x              $this->ready[$id] = $fiber;
    229                 }
    230             }
    231
    232             /**
    233              * @psalm-return Fiber
    234              * @phpstan-return Fiber<mixed, mixed, mixed, mixed>
    235              */
+   236   819x      private static function current(): Fiber
    237             {
+   238   819x          return Fiber::getCurrent() ?? throw new LogicException('A loop wait runs only inside Loop::run().');
    239             }
    240
    241             /** @param resource $socket */
+   242   781x      private function await($socket, bool $write, Deadline $deadline): void
    243             {
+   244   781x          $fiber = self::current();
+   245   781x          $this->waiting[spl_object_id($fiber)] = [$fiber, $socket, $write, $deadline];
    246
+   247   781x          if (Fiber::suspend() !== true) {
+   248    50x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    249                 }
    250             }
    251
+   252   811x      private function tick(): void
    253             {
+   254   811x          $read = [];
+   255   811x          $write = [];
+   256   811x          $timeout = $this->ready === [] ? null : 0.0;
    257
+   258   811x          foreach ($this->waiting as $id => [$fiber, $socket, $forWrite, $deadline]) {
+   259   780x              if (!\is_resource($socket)) {
+   260     1x                  unset($this->waiting[$id]);
+   261     1x                  $this->ready[$id] = $fiber;
+   262     1x                  $timeout = 0.0;
    263
+   264     1x                  continue;
    265                     }
    266
+   267   780x              $forWrite ? $write[] = $socket : $read[] = $socket;
+   268   780x              $timeout = self::sooner($timeout, $deadline->remaining());
    269                 }
    270
+   271   811x          $now = hrtime(true);
    272
+   273   811x          foreach ($this->timers as [, $due]) {
+   274    74x              $timeout = self::sooner($timeout, (float) max(0, $due - $now) / 1e9);
    275                 }
    276
+   277   811x          foreach ($this->parked as [, $deadline]) {
+   278   110x              if ($deadline instanceof Deadline) {
+   279    79x                  $timeout = self::sooner($timeout, $deadline->remaining());
    280                     }
    281                 }
    282
+   283   811x          if ($read === [] && $write === []) {
+   284   135x              if ($timeout === null) {
+   285     1x                  throw new LogicException('A Fiber is parked on the loop with nothing left to wake it.');
    286                     }
    287
+   288   134x              if ($timeout > 0.0) {
+   289    53x                  usleep((int) ceil($timeout * 1e6));
    290                     }
    291
+   292   134x              $readable = [];
+   293   134x              $writable = [];
    294                 } else {
+   295   780x              [$readable, $writable] = $this->poller->wait($read, $write, $timeout);
    296                 }
    297
+   298   810x          $resume = [];
    299
+   300   810x          foreach ($this->waiting as $id => [$fiber, $socket, $forWrite, $deadline]) {
+   301   780x              $ready = in_array($socket, $forWrite ? $writable : $readable, true);
    302
+   303   780x              if ($ready || $deadline->passed()) {
+   304   778x                  unset($this->waiting[$id]);
+   305   778x                  $resume[] = [$fiber, $ready];
    306                     }
    307                 }
    308
+   309   810x          $now = hrtime(true);
    310
+   311   810x          foreach ($this->timers as $id => [$fiber, $due]) {
+   312    74x              if ($due <= $now) {
+   313    72x                  unset($this->timers[$id]);
+   314    72x                  $resume[] = [$fiber, true];
    315                     }
    316                 }
    317
+   318   810x          foreach ($this->parked as $id => [$fiber, $deadline]) {
+   319   109x              if ($deadline instanceof Deadline && $deadline->passed()) {
+   320    31x                  unset($this->parked[$id]);
+   321    31x                  $resume[] = [$fiber, false];
    322                     }
    323                 }
    324
+   325   810x          foreach ($this->ready as $fiber) {
+   326   119x              $resume[] = [$fiber, true];
    327                 }
    328
+   329   810x          $this->ready = [];
+   330   810x          $this->cancelled = [];
    331
+   332   810x          foreach ($resume as [$fiber, $value]) {
+   333   810x              if (isset($this->cancelled[spl_object_id($fiber)])) {
+   334     1x                  continue;
    335                     }
    336
+   337   810x              $this->step($fiber, static fn(): mixed => $fiber->resume($value));
    338                 }
    339             }
    340
    341             /**
    342              * @psalm-param Fiber $fiber
    343              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    344              * @param Closure(): mixed $go
    345              */
+   346   862x      private function step(Fiber $fiber, Closure $go): void
    347             {
+   348   862x          if ($go() === Signal::Finished) {
+   349   749x              $this->retire($fiber);
    350
+   351   749x              return;
    352                 }
    353
+   354   820x          if (!$fiber->isSuspended()) {
+   355     2x              return;
    356                 }
    357
+   358   820x          $id = spl_object_id($fiber);
    359
+   360   820x          if (isset($this->waiting[$id]) || isset($this->timers[$id]) || isset($this->parked[$id]) || isset($this->ready[$id])) {
+   361   816x              return;
    362                 }
    363
+   364     7x          throw new ForeignSuspension($fiber);
    365             }
    366
    367             /**
    368              * @psalm-return Fiber
    369              * @phpstan-return Fiber<mixed, mixed, mixed, mixed>
    370              */
+   371   862x      private static function worker(): Fiber
    372             {
+   373   141x          return new Fiber(static function (Task $task): void {
    374                     for (;;) {
+   375   862x                  $task->run();
+   376   750x                  unset($task);
    377
    378                         try {
+   379   805x                      $task = self::next(Fiber::suspend(Signal::Finished));
+   380    19x                  } catch (FiberError) {
+   381   862x                      return;
    382                         }
    383                     }
+   384   141x          });
    385             }
    386
+   387   787x      private static function next(mixed $resumed): Task
    388             {
+   389   787x          return $resumed instanceof Task ? $resumed : throw new LogicException('A Fiber the loop keeps for reuse was resumed from outside the loop. Do not resume a Fiber taken from Fiber::getCurrent() inside a request.');
    390             }
    391
    392             /**
    393              * @psalm-param Fiber $fiber
    394              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    395              */
+   396   749x      private function retire(Fiber $fiber): void
    397             {
+   398   749x          unset($this->tasks[spl_object_id($fiber)], $this->fibers[$fiber]);
    399
+   400   749x          if (count(self::$spare) < self::SPARE) {
+   401   749x              self::$spare[] = $fiber;
    402                 }
    403             }
    404
+   405   173x      private function abandonAll(): void
    406             {
+   407   173x          $this->tasks = [];
    408
+   409   173x          for ($round = 0; $round < 8; ++$round) {
+   410   173x              $fibers = [];
    411
+   412   173x              foreach ([...$this->waiting, ...$this->timers, ...$this->parked] as [$fiber]) {
+   413     9x                  $fibers[] = $fiber;
    414                     }
    415
+   416   173x              $fibers = [...$fibers, ...array_values($this->ready)];
    417
+   418   173x              if ($fibers === []) {
+   419   172x                  return;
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
+   442   800x      private static function sooner(?float $timeout, float $seconds): float
    443             {
+   444   800x          return $timeout === null ? $seconds : min($timeout, $seconds);
    445             }
    446         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
