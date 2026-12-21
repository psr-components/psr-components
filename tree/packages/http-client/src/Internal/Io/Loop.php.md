[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Loop.php`

# `packages/http-client/src/Internal/Io/Loop.php`

**100.0%** of lines covered: 134 of 134.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Io/Loop.php) at `dafbbc2`

## Uncovered lines

None.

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
     38              * @psalm-var array<int, array{Fiber, resource, bool, Deadline}>
     39              * @phpstan-var array<int, array{Fiber<mixed, mixed, mixed, mixed>, resource, bool, Deadline}>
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
+    70   573x      public function __construct(private readonly Poller $poller = new SelectPoller())
     71             {
+    72   573x          $this->fibers = new WeakMap();
     73             }
     74
+    75   485x      public static function active(): ?self
     76             {
+    77   485x          return self::$active;
     78             }
     79
+    80   480x      public static function running(): self
     81             {
+    82   480x          return self::$active ?? throw new LogicException('A loop wait runs only inside Loop::run().');
     83             }
     84
     85             /**
     86              * @template T
     87              * @param Closure(): T $task
     88              * @return T
     89              */
+    90   540x      public function run(Closure $task): mixed
     91             {
+    92   540x          return Waiting::within($this, fn(): mixed => $this->drive($task));
     93             }
     94
     95             /**
     96              * @template T
     97              * @param Closure(): T $task
     98              * @return T
     99              */
+   100   540x      private function drive(Closure $task): mixed
    101             {
+   102   540x          $previous = self::$active;
+   103   540x          self::$active = $this;
    104
    105                 try {
+   106   540x              $main = $this->spawn($task);
    107
+   108   529x              while (!$main->done) {
+   109   497x                  $this->tick();
    110                     }
    111
    112                     /** @var T $result */
+   113   434x              $result = $main->result;
    114
+   115   434x              return $result;
+   116   150x          } catch (Throwable $error) {
+   117   150x              $this->abandonAll();
    118
+   119   150x              throw $error;
    120                 } finally {
+   121   540x              self::$active = $previous;
    122                 }
    123             }
    124
+   125   540x      public function spawn(Closure $task): Task
    126             {
+   127   540x          $fiber = array_pop(self::$spare);
+   128   540x          $fiber = $fiber instanceof Fiber && $fiber->isSuspended() ? $fiber : self::worker();
+   129   540x          $spawned = new Task($fiber, $task);
+   130   540x          $this->fibers[$fiber] = true;
+   131   540x          $this->tasks[spl_object_id($fiber)] = $spawned;
+   132   540x          $this->step($fiber, $fiber->isStarted() ? static fn(): mixed => $fiber->resume($spawned) : static fn(): mixed => $fiber->start($spawned));
    133
+   134   535x          return $spawned;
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
+   148   431x      public function readable($socket, Deadline $deadline): void
    149             {
+   150   431x          $this->await($socket, false, $deadline);
    151             }
    152
    153             /** @param resource $socket */
+   154   463x      public function writable($socket, Deadline $deadline): void
    155             {
+   156   463x          $this->await($socket, true, $deadline);
    157             }
    158
    159             #[Override]
+   160    44x      public function sleep(float|int $seconds): void
    161             {
+   162    44x          $fiber = self::current();
+   163    43x          $this->timers[spl_object_id($fiber)] = [$fiber, hrtime(true) + (int) round(max(0.0, (float) $seconds) * 1e9)];
+   164    43x          Fiber::suspend();
    165             }
    166
+   167   177x      public function share(): void
    168             {
+   169   177x          $fiber = Fiber::getCurrent();
    170
+   171   177x          if ($fiber instanceof Fiber && count($this->tasks) > 1 && isset($this->tasks[spl_object_id($fiber)])) {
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
+   185    68x      public function park(?Deadline $deadline = null): bool
    186             {
+   187    68x          $fiber = self::current();
+   188    67x          $this->parked[spl_object_id($fiber)] = [$fiber, $deadline];
    189
+   190    67x          return Fiber::suspend() === true;
    191             }
    192
    193             /**
    194              * @psalm-param Fiber $fiber
    195              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    196              */
+   197     7x      public function cancel(Fiber $fiber): void
    198             {
+   199     7x          $id = spl_object_id($fiber);
+   200     7x          unset($this->waiting[$id], $this->timers[$id], $this->parked[$id], $this->ready[$id], $this->tasks[$id]);
+   201     7x          $this->cancelled[$id] = true;
    202             }
    203
    204             /**
    205              * @psalm-param Fiber $fiber
    206              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    207              */
+   208    80x      public function wake(Fiber $fiber): void
    209             {
+   210    80x          $id = spl_object_id($fiber);
    211
+   212    80x          if (isset($this->parked[$id])) {
+   213    59x              unset($this->parked[$id]);
+   214    59x              $this->ready[$id] = $fiber;
    215                 }
    216             }
    217
    218             /**
    219              * @psalm-return Fiber
    220              * @phpstan-return Fiber<mixed, mixed, mixed, mixed>
    221              */
+   222   505x      private static function current(): Fiber
    223             {
+   224   505x          return Fiber::getCurrent() ?? throw new LogicException('A loop wait runs only inside Loop::run().');
    225             }
    226
    227             /** @param resource $socket */
+   228   467x      private function await($socket, bool $write, Deadline $deadline): void
    229             {
+   230   467x          $fiber = self::current();
+   231   467x          $this->waiting[spl_object_id($fiber)] = [$fiber, $socket, $write, $deadline];
    232
+   233   467x          if (Fiber::suspend() !== true) {
+   234    15x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    235                 }
    236             }
    237
+   238   497x      private function tick(): void
    239             {
+   240   497x          $read = [];
+   241   497x          $write = [];
+   242   497x          $timeout = $this->ready === [] ? null : 0.0;
    243
+   244   497x          foreach ($this->waiting as [, $socket, $forWrite, $deadline]) {
+   245   466x              $forWrite ? $write[] = $socket : $read[] = $socket;
+   246   466x              $timeout = self::sooner($timeout, $deadline->remaining());
    247                 }
    248
+   249   497x          $now = hrtime(true);
    250
+   251   497x          foreach ($this->timers as [, $due]) {
+   252    39x              $timeout = self::sooner($timeout, (float) max(0, $due - $now) / 1e9);
    253                 }
    254
+   255   497x          foreach ($this->parked as [, $deadline]) {
+   256    62x              if ($deadline instanceof Deadline) {
+   257    33x                  $timeout = self::sooner($timeout, $deadline->remaining());
    258                     }
    259                 }
    260
+   261   497x          if ($read === [] && $write === []) {
+   262    80x              if ($timeout === null) {
+   263     1x                  throw new LogicException('A Fiber is parked on the loop with nothing left to wake it.');
    264                     }
    265
+   266    79x              if ($timeout > 0.0) {
+   267    33x                  usleep((int) ceil($timeout * 1e6));
    268                     }
    269
+   270    79x              $readable = [];
+   271    79x              $writable = [];
    272                 } else {
+   273   466x              [$readable, $writable] = $this->poller->wait($read, $write, $timeout);
    274                 }
    275
+   276   496x          $resume = [];
    277
+   278   496x          foreach ($this->waiting as $id => [$fiber, $socket, $forWrite, $deadline]) {
+   279   466x              $ready = in_array($socket, $forWrite ? $writable : $readable, true);
    280
+   281   466x              if ($ready || $deadline->passed()) {
+   282   466x                  unset($this->waiting[$id]);
+   283   466x                  $resume[] = [$fiber, $ready];
    284                     }
    285                 }
    286
+   287   496x          $now = hrtime(true);
    288
+   289   496x          foreach ($this->timers as $id => [$fiber, $due]) {
+   290    39x              if ($due <= $now) {
+   291    37x                  unset($this->timers[$id]);
+   292    37x                  $resume[] = [$fiber, true];
    293                     }
    294                 }
    295
+   296   496x          foreach ($this->parked as $id => [$fiber, $deadline]) {
+   297    61x              if ($deadline instanceof Deadline && $deadline->passed()) {
+   298     9x                  unset($this->parked[$id]);
+   299     9x                  $resume[] = [$fiber, false];
    300                     }
    301                 }
    302
+   303   496x          foreach ($this->ready as $fiber) {
+   304    72x              $resume[] = [$fiber, true];
    305                 }
    306
+   307   496x          $this->ready = [];
+   308   496x          $this->cancelled = [];
    309
+   310   496x          foreach ($resume as [$fiber, $value]) {
+   311   496x              if (isset($this->cancelled[spl_object_id($fiber)])) {
+   312     1x                  continue;
    313                     }
    314
+   315   496x              $this->step($fiber, static fn(): mixed => $fiber->resume($value));
    316                 }
    317             }
    318
    319             /**
    320              * @psalm-param Fiber $fiber
    321              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    322              * @param Closure(): mixed $go
    323              */
+   324   540x      private function step(Fiber $fiber, Closure $go): void
    325             {
+   326   540x          if ($go() === Signal::Finished) {
+   327   441x              $this->retire($fiber);
    328
+   329   441x              return;
    330                 }
    331
+   332   506x          if (!$fiber->isSuspended()) {
+   333     2x              return;
    334                 }
    335
+   336   506x          $id = spl_object_id($fiber);
    337
+   338   506x          if (isset($this->waiting[$id]) || isset($this->timers[$id]) || isset($this->parked[$id]) || isset($this->ready[$id])) {
+   339   502x              return;
    340                 }
    341
+   342     7x          throw new ForeignSuspension($fiber);
    343             }
    344
    345             /**
    346              * @psalm-return Fiber
    347              * @phpstan-return Fiber<mixed, mixed, mixed, mixed>
    348              */
+   349   540x      private static function worker(): Fiber
    350             {
+   351   110x          return new Fiber(static function (Task $task): void {
    352                     for (;;) {
+   353   540x                  $task->run();
+   354   442x                  unset($task);
    355
    356                         try {
+   357   487x                      $task = self::next(Fiber::suspend(Signal::Finished));
+   358    12x                  } catch (FiberError) {
+   359   540x                      return;
    360                         }
    361                     }
+   362   110x          });
    363             }
    364
+   365   468x      private static function next(mixed $resumed): Task
    366             {
+   367   468x          return $resumed instanceof Task ? $resumed : throw new LogicException('A Fiber the loop keeps for reuse was resumed from outside the loop. Do not resume a Fiber taken from Fiber::getCurrent() inside a request.');
    368             }
    369
    370             /**
    371              * @psalm-param Fiber $fiber
    372              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    373              */
+   374   441x      private function retire(Fiber $fiber): void
    375             {
+   376   441x          unset($this->tasks[spl_object_id($fiber)], $this->fibers[$fiber]);
    377
+   378   441x          if (count(self::$spare) < self::SPARE) {
+   379   441x              self::$spare[] = $fiber;
    380                 }
    381             }
    382
+   383   150x      private function abandonAll(): void
    384             {
+   385   150x          $this->tasks = [];
    386
+   387   150x          for ($round = 0; $round < 8; ++$round) {
+   388   150x              $fibers = [];
    389
+   390   150x              foreach ([...$this->waiting, ...$this->timers, ...$this->parked] as [$fiber]) {
+   391     8x                  $fibers[] = $fiber;
    392                     }
    393
+   394   150x              $fibers = [...$fibers, ...array_values($this->ready)];
    395
+   396   150x              if ($fibers === []) {
+   397   149x                  return;
    398                     }
    399
+   400     8x              $this->waiting = [];
+   401     8x              $this->timers = [];
+   402     8x              $this->parked = [];
+   403     8x              $this->ready = [];
    404
+   405     8x              foreach ($fibers as $fiber) {
    406                         try {
+   407     8x                      $fiber->throw(new Abandoned('The loop stopped.'));
+   408     5x                  } catch (Throwable) {
    409                         }
    410                     }
    411                 }
    412
+   413     1x          $this->waiting = [];
+   414     1x          $this->timers = [];
+   415     1x          $this->parked = [];
+   416     1x          $this->ready = [];
+   417     1x          $this->tasks = [];
    418             }
    419
+   420   486x      private static function sooner(?float $timeout, float $seconds): float
    421             {
+   422   486x          return $timeout === null ? $seconds : min($timeout, $seconds);
    423             }
    424         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
