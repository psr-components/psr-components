[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Loop.php`

# `packages/async/src/Internal/Loop.php`

**100.0%** of lines covered: 379 of 379.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/async/src/Internal/Loop.php) at `2b67f72`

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
      7         use Closure;
      8         use DateTimeInterface;
      9         use Exception;
     10         use Fiber;
     11         use FiberError;
     12         use LogicException;
     13         use Override;
     14         use Psr\Clock\ClockInterface;
     15         use Psr\Log\LoggerInterface;
     16         use Psr\Log\LogLevel;
     17         use PsrComponents\Async\Backend;
     18         use PsrComponents\Async\Exceptions\Cancelled;
     19         use PsrComponents\Async\Exceptions\Deadlock;
     20         use PsrComponents\Async\Exceptions\FiberLimit;
     21         use PsrComponents\Async\Exceptions\ForeignSuspension;
     22         use PsrComponents\Clock\Scheduler;
     23         use PsrComponents\Clock\SystemClock;
     24         use PsrComponents\Clock\VirtualClock;
     25         use PsrComponents\Clock\Waiting;
     26         use ReflectionFiber;
     27         use ReflectionFunction;
     28         use Throwable;
     29
     30         /** @internal */
     31         final class Loop implements Scheduler
     32         {
     33             public const int SPARE = 64;
     34
     35             public const int PROBE = 4_096;
     36
     37             public const string MAPPINGS = '/proc/sys/vm/max_map_count';
     38
     39             public const int BUDGET = 128;
     40
     41             private const int LATEST = 9_223_372_036_854_775_000;
     42
     43             private static ?Strand $current = null;
     44
     45             private static ?self $default = null;
     46
     47             private static int $dying = 0;
     48
     49             /**
     50              * @psalm-var list<Fiber>
     51              * @phpstan-var list<Fiber<mixed, mixed, mixed, mixed>>
     52              */
     53             private static array $spare = [];
     54
     55             private static int $alive = 0;
     56
     57             private static int $unstarted = 0;
     58
     59             private static int $cap = self::PROBE;
     60
     61             private static ?int $capacity = null;
     62
     63             private static string $mappings = self::MAPPINGS;
     64
     65             private static ?Closure $worker = null;
     66
     67             private static bool $idle = false;
     68
     69             /** @var list<Strand> */
     70             private array $ready = [];
     71
     72             /** @var list<array{LoggerInterface, string, string, array<string, mixed>}> */
     73             private array $pending = [];
     74
     75             private ?self $outer = null;
     76
     77             private ?Timers $timers = null;
     78
     79             private bool $driving = false;
     80
     81             private int $budget = self::BUDGET;
     82
     83             private ?Deadlock $deadlock = null;
     84
     85             private bool $announced = false;
     86
     87             private bool $measured = true;
     88
     89             private bool $nested = false;
     90
     91             private readonly ?VirtualClock $virtual;
     92
     93             private readonly int $origin;
     94
     95             public readonly Backend $backend;
     96
+    97   203x      public function __construct(
     98                 private readonly ClockInterface $clock,
     99                 public readonly ?LoggerInterface $logger,
    100                 public readonly int $stall,
    101                 private ?Driver $driver = null,
    102                 ?Backend $backend = null,
    103             ) {
+   104   203x          $this->backend = $backend ?? Drivers::detect();
+   105   203x          $this->virtual = $clock instanceof VirtualClock ? $clock : null;
+   106   203x          $this->origin = $this->virtual instanceof VirtualClock ? self::microseconds($this->virtual->now()) : 0;
    107             }
    108
+   109   278x      public static function strand(): ?Strand
    110             {
+   111   278x          $strand = self::$current;
    112
+   113   278x          if (!$strand instanceof Strand) {
+   114   267x              return null;
    115                 }
    116
+   117   265x          $fiber = Fiber::getCurrent();
    118
+   119   265x          if ($strand->fiber === $fiber) {
+   120   260x              return $strand;
    121                 }
    122
+   123    15x          return $fiber instanceof Fiber && spl_object_id($fiber) === self::$dying ? $strand : null;
    124             }
    125
    126             /**
    127              * @template T
    128              * @param Closure(): T $call
    129              * @return T
    130              */
+   131    94x      public static function outside(Closure $call): mixed
    132             {
+   133    94x          return (self::$default ??= new self(new SystemClock(), null, 100_000_000))->run($call);
    134             }
    135
    136             /** @internal */
+   137    37x      public static function drain(): void
    138             {
+   139    37x          self::$spare = [];
    140             }
    141
    142             /**
    143              * @template T
    144              * @param Closure(): T $main
    145              * @return T
    146              */
+   147   282x      public function run(Closure $main): mixed
    148             {
+   149   282x          if ($this->driving) {
+   150     5x              $nested = new self($this->clock, $this->logger, $this->stall, backend: $this->backend);
+   151     5x              $nested->announced = true;
+   152     5x              $nested->nested = true;
    153
+   154     5x              return $nested->run($main);
    155                 }
    156
+   157   282x          $running = self::$current;
+   158   282x          $outer = $running instanceof Strand ? $running->loop->outer ?? $running->loop : null;
    159
+   160   282x          if (!$this->announced) {
+   161   199x              $this->announced = true;
+   162   199x              $message = 'The async runtime uses the {backend} backend.';
+   163   199x              $context = ['backend' => strtolower($this->backend->name)];
    164
+   165   199x              if ($outer instanceof self && $this->logger instanceof LoggerInterface) {
+   166     9x                  $outer->pending[] = [$this->logger, LogLevel::DEBUG, $message, $context];
    167                     } else {
+   168   199x                  $this->log(LogLevel::DEBUG, $message, $context);
    169                     }
    170                 }
    171
+   172   282x          if (self::$alive + self::$unstarted >= self::$cap) {
+   173     2x              self::admit();
    174                 }
    175
+   176   282x          $root = new Strand($this, $main);
+   177   282x          self::$current = null;
+   178   282x          $this->measured = !$running instanceof Strand && !$this->nested;
+   179   282x          $this->outer = $outer;
+   180   282x          $this->driving = true;
    181
    182                 try {
+   183   282x              Waiting::within($this, function () use ($root): void {
    184                         try {
+   185   282x                      $this->drive($root);
+   186    18x                  } catch (Throwable $exception) {
+   187    17x                      $this->discard($root);
    188
+   189    17x                      throw $exception;
    190                         } finally {
+   191   282x                      if (!$root->done) {
+   192     1x                          $this->discard($root);
    193                             }
    194                         }
+   195   282x              });
    196                 } finally {
+   197   282x              $this->outer = null;
+   198   282x              $this->driving = false;
+   199   282x              self::$current = $running;
    200
+   201   282x              if ($this->pending !== []) {
+   202     3x                  $this->report();
    203                     }
    204                 }
    205
+   206   278x          $deadlock = $this->deadlock;
    207
+   208   278x          if ($deadlock instanceof Deadlock) {
+   209    12x              $this->deadlock = null;
    210
+   211    12x              throw $deadlock;
    212                 }
    213
+   214   270x          if ($root->error instanceof Throwable) {
+   215    70x              throw $root->error;
    216                 }
    217
    218                 /** @var T $result */
+   219   231x          $result = $root->result;
    220
+   221   231x          return $result;
    222             }
    223
+   224   181x      public function start(Frame $home, Closure $work): Strand
    225             {
+   226   181x          if (self::$alive + self::$unstarted >= self::$cap) {
+   227    21x              self::admit();
    228                 }
    229
+   230   181x          ++self::$unstarted;
+   231   181x          $strand = new Strand($this, $work, $home);
+   232   181x          $first = $home->firstChild;
    233
+   234   181x          if ($first instanceof Strand) {
+   235   116x              $strand->nextSibling = $first;
+   236   116x              $first->previousSibling = $strand;
    237                 }
    238
+   239   181x          $home->firstChild = $strand;
+   240   181x          ++$home->children;
+   241   181x          $strand->halted = $home->cancelled;
+   242   181x          $strand->cancelled = $home->cancelled;
+   243   181x          $this->ready[] = $strand;
    244
+   245   181x          return $strand;
    246             }
    247
+   248     2x      public function inline(Strand $strand): void
    249             {
+   250     2x          --self::$unstarted;
+   251     2x          $strand->cancel();
+   252     2x          $strand->run();
    253             }
    254
+   255    30x      public function drop(Throwable $error): void
    256             {
+   257    30x          if ($this->logger instanceof LoggerInterface) {
+   258    21x              $loop = $this->outer ?? $this;
+   259    21x              $loop->pending[] = [$this->logger, LogLevel::WARNING, 'A scope dropped {class} while it unwound: {message}', [
+   260    21x                  'class' => $error::class,
+   261    21x                  'message' => $error->getMessage(),
+   262    21x                  'exception' => $error,
+   263    21x              ]];
    264                 }
    265             }
    266
+   267   190x      public function park(?Queue $queue = null): mixed
    268             {
+   269   190x          $strand = self::$current ?? throw new LogicException('Only a running task can park; call park() from inside Runtime::run().');
    270
+   271   190x          if ($strand->cancelled) {
+   272     1x              throw new Cancelled();
    273                 }
    274
+   275   190x          if ($strand->deadlines > 0) {
+   276     6x              $this->arm($strand);
    277                 }
    278
+   279   190x          $queue?->push($strand);
+   280   190x          $strand->state = Strand::WAITING;
+   281   190x          Fiber::suspend();
+   282   171x          $strand->state = Strand::RUNNING;
+   283   171x          $failure = $strand->failure;
    284
+   285   171x          if ($failure instanceof Throwable) {
+   286    93x              $strand->failure = null;
    287
+   288    93x              throw $failure;
    289                 }
    290
    291                 try {
+   292   119x              return $strand->value;
    293                 } finally {
+   294   119x              $strand->value = null;
    295                 }
    296             }
    297
+   298   138x      public function join(Strand $strand): void
    299             {
+   300   138x          if ($strand->deadlines > 0) {
+   301     5x              $this->arm($strand);
    302                 }
    303
+   304   138x          $strand->state = Strand::WAITING;
+   305   138x          Fiber::suspend();
+   306   137x          $strand->state = Strand::RUNNING;
    307             }
    308
+   309   198x      public function wake(Strand $strand, mixed $value = null): void
    310             {
+   311   198x          if ($strand->state === Strand::WAITING) {
+   312   197x              $strand->value = $value;
+   313   197x              $this->schedule($strand);
    314                 }
    315             }
    316
+   317     3x      public function fail(Strand $strand, Throwable $error): void
    318             {
+   319     3x          if ($strand->state === Strand::WAITING) {
+   320     3x              $strand->failure = $error;
+   321     3x              $this->schedule($strand);
    322                 }
    323             }
    324
+   325   121x      public function interrupt(Strand $strand): void
    326             {
+   327   121x          $state = $strand->state;
    328
+   329   121x          if ($state === Strand::WAITING) {
+   330    96x              $strand->failure = new Cancelled();
+   331    96x              $this->schedule($strand);
+   332    31x          } elseif ($state === Strand::PASSING) {
+   333     7x              $strand->failure = new Cancelled();
    334                 }
    335             }
    336
+   337    37x      public function deadline(Frame $frame, int $nanoseconds): void
    338             {
+   339    37x          $now = $this->virtual instanceof VirtualClock ? $this->now() : hrtime(true);
+   340    37x          $frame->due = $nanoseconds < self::LATEST - $now ? $now + $nanoseconds : self::LATEST;
+   341    37x          $frame->pending = true;
+   342    37x          ++$frame->owner->deadlines;
    343             }
    344
+   345    16x      public function clear(Waiter $waiter): void
    346             {
+   347    16x          $this->timers?->clear($waiter);
    348             }
    349
+   350    33x      public function tick(): void
    351             {
+   352    33x          if (--$this->budget > 0) {
+   353    33x              return;
    354                 }
    355
+   356     8x          $this->pass();
    357             }
    358
    359             #[Override]
+   360   138x      public function sleep(float|int $seconds): void
    361             {
+   362   138x          $nanoseconds = Options::nanoseconds('seconds', $seconds);
+   363   133x          $strand = self::$current ?? throw new LogicException('Only a running task can sleep on the loop; call it from inside Runtime::run().');
    364
+   365   133x          if ($strand->cancelled) {
+   366     8x              throw new Cancelled();
    367                 }
    368
+   369   132x          $this->virtual?->record($seconds);
    370
+   371   132x          if ($nanoseconds === 0) {
+   372     5x              $this->pass();
    373
+   374     4x              return;
    375                 }
    376
+   377   129x          if ($strand->deadlines > 0) {
+   378    20x              $this->arm($strand);
    379                 }
    380
+   381   129x          $now = $this->now();
+   382   129x          ($this->timers ??= new Timers())->set($strand, $nanoseconds < self::LATEST - $now ? $now + $nanoseconds : self::LATEST);
+   383   129x          $this->park();
    384             }
    385
    386             #[Override]
+   387   135x      public function pass(): void
    388             {
+   389   135x          $strand = self::$current ?? throw new LogicException('Only a running task can pass; call it from inside Runtime::run().');
    390
+   391   135x          if ($strand->cancelled) {
+   392     5x              throw new Cancelled();
    393                 }
    394
+   395   133x          if ($strand->deadlines > 0) {
+   396     5x              $this->arm($strand);
    397                 }
    398
+   399   133x          $strand->state = Strand::PASSING;
+   400   133x          $this->ready[] = $strand;
+   401   133x          Fiber::suspend();
+   402   133x          $strand->state = Strand::RUNNING;
+   403   133x          $failure = $strand->failure;
    404
+   405   133x          if ($failure instanceof Throwable) {
+   406     7x              $strand->failure = null;
    407
+   408     7x              throw $failure;
    409                 }
    410             }
    411
    412             /** @param resource $stream */
+   413    34x      public function ready(mixed $stream, bool $write): void
    414             {
+   415    34x          $strand = self::$current ?? throw new LogicException('Only a running task can wait for a stream; call it from inside Runtime::run().');
+   416    34x          $driver = $this->driver();
+   417    34x          $driver->watch($stream, $write, $strand);
    418
+   419    34x          if ($strand->cancelled) {
+   420     1x              $driver->unwatch($stream, $write, $strand);
    421
+   422     1x              throw new Cancelled();
    423                 }
    424
+   425    33x          $strand->stream = $stream;
+   426    33x          $strand->writing = $write;
+   427    33x          $this->park();
    428             }
    429
    430             /** @param resource $stream */
+   431     3x      public function callback(mixed $stream, bool $write, Closure $callback): void
    432             {
+   433     3x          $this->driver()->watch($stream, $write, $callback);
    434             }
    435
    436             /**
    437              * @psalm-param Fiber $fiber
    438              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    439              */
    440             #[Override]
+   441     5x      public function owns(Fiber $fiber): bool
    442             {
+   443     5x          $strand = self::$current;
    444
+   445     5x          return $strand instanceof Strand && $strand->loop === $this && ($strand->fiber === $fiber || spl_object_id($fiber) === self::$dying);
    446             }
    447
+   448   282x      private function drive(Strand $root): void
    449             {
+   450   282x          ++self::$unstarted;
+   451   282x          $this->ready[] = $root;
    452
    453                 for (;;) {
+   454   282x              $ready = $this->ready;
+   455   282x              $this->ready = [];
    456
+   457   282x              if (!$this->logger instanceof LoggerInterface || !$this->measured) {
+   458   254x                  foreach ($ready as $strand) {
+   459   254x                      $this->step($strand);
    460
+   461   254x                      if ($this->pending !== []) {
+   462     8x                          $this->report();
    463                             }
    464                         }
    465                     } else {
+   466    40x                  foreach ($ready as $strand) {
+   467    40x                      $began = hrtime(true);
+   468    40x                      $this->step($strand);
+   469    40x                      $elapsed = hrtime(true) - $began;
    470
+   471    40x                      if ($elapsed > $this->stall) {
+   472    14x                          $this->stalled($strand, $elapsed);
    473                             }
    474
+   475    40x                      if ($this->pending !== []) {
+   476    16x                          $this->report();
    477                             }
    478                         }
    479                     }
    480
+   481   282x              if ($root->done) {
+   482   278x                  $this->ready = [];
    483
+   484   278x                  if ($this->driver instanceof Driver && $this->driver->watching() > 0) {
+   485     3x                      $this->driver = null;
    486                         }
    487
+   488   278x                  break;
    489                     }
    490
+   491   248x              $due = null;
+   492   248x              $now = 0;
+   493   248x              $timers = $this->timers;
    494
+   495   248x              if ($timers instanceof Timers && $timers->count() > 0) {
+   496   125x                  $now = $this->now();
    497
+   498   119x                  while (($waiter = $timers->take($now)) instanceof Waiter) {
+   499    94x                      if ($waiter instanceof Strand) {
+   500    75x                          $this->wake($waiter);
+   501    20x                      } elseif ($waiter instanceof Frame) {
+   502    20x                          $waiter->expire();
    503                             }
    504                         }
    505
+   506   119x                  $due = $timers->due();
    507                     }
    508
+   509   247x              $watching = $this->driver instanceof Driver && $this->driver->watching() > 0;
    510
+   511   247x              if ($this->ready !== []) {
+   512   229x                  if ($watching) {
+   513     8x                      $this->poll(0);
    514                         }
+   515   126x              } elseif ($due === null || ($watching && $this->virtual instanceof VirtualClock)) {
+   516    41x                  if (!$watching) {
+   517    17x                      if ($this->deadlock instanceof Deadlock) {
+   518     5x                          throw $this->deadlock;
    519                             }
    520
+   521    17x                      $this->deadlock = $this->deadlocked($root);
    522
+   523    17x                      continue;
    524                         }
    525
+   526    26x                  $this->poll(null);
+   527    92x              } elseif ($this->virtual instanceof VirtualClock) {
+   528    76x                  $microseconds = intdiv($due - $now + 999, 1_000);
+   529    76x                  $this->virtual->advance(intdiv($microseconds, 1_000_000));
+   530    76x                  $this->virtual->advance(($microseconds % 1_000_000) / 1_000_000);
    531                     } else {
+   532   282x                  $this->poll($due - $now);
    533                     }
    534                 }
    535             }
    536
+   537    35x      private function arm(Strand $strand): void
    538             {
+   539    35x          $frames = [];
    540
+   541    35x          for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   542    35x              if ($frame->pending) {
+   543    35x                  $frame->pending = false;
+   544    35x                  $frames[] = $frame;
    545                     }
    546                 }
    547
+   548    35x          $strand->deadlines = 0;
+   549    35x          $timers = $this->timers ??= new Timers();
    550
+   551    35x          for ($index = count($frames) - 1; $index >= 0; --$index) {
+   552    35x              $timers->set($frames[$index], $frames[$index]->due);
    553                 }
    554             }
    555
+   556    18x      private function discard(Strand $root): void
    557             {
+   558    18x          $this->forget($root);
+   559    18x          $this->release($root);
+   560    18x          $this->ready = [];
+   561    18x          $this->timers = null;
+   562    18x          $this->driver = null;
+   563    18x          $this->deadlock = null;
    564             }
    565
+   566    17x      private function deadlocked(Strand $root): Deadlock
    567             {
+   568    17x          $waiting = [];
+   569    17x          $strands = [$root];
    570
+   571    17x          while (($strand = array_pop($strands)) instanceof Strand) {
+   572    17x              if ($strand->fiber instanceof Fiber) {
+   573    17x                  $waiting[] = self::where($strand->fiber);
    574                     }
    575
+   576    17x              for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   577     7x                  for ($child = $frame->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
+   578     7x                      $strands[] = $child;
    579                         }
    580                     }
    581                 }
    582
+   583    17x          $root->cancel();
    584
+   585    17x          return new Deadlock($waiting);
    586             }
    587
    588             /**
    589              * @psalm-param Fiber $fiber
    590              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    591              */
+   592    17x      private static function where(Fiber $fiber): string
    593             {
+   594    17x          $source = dirname(__DIR__) . DIRECTORY_SEPARATOR;
+   595    17x          $innermost = null;
    596
+   597    17x          foreach (new ReflectionFiber($fiber)->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) {
+   598    17x              if (!is_array($call) || !isset($call['file'], $call['line']) || !is_string($call['file']) || !is_int($call['line'])) {
+   599     5x                  continue;
    600                     }
    601
+   602    17x              $where = $call['file'] . ':' . $call['line'];
    603
+   604    17x              if (!str_starts_with($where, $source)) {
+   605    15x                  return $where;
    606                     }
    607
+   608    17x              $innermost ??= $where;
    609                 }
    610
+   611     5x          return $innermost ?? 'an unknown place';
    612             }
    613
+   614    39x      private function release(Strand $from): void
    615             {
+   616    39x          $strands = [$from];
+   617    39x          $fibers = [];
    618
+   619    39x          while (($strand = array_pop($strands)) instanceof Strand) {
+   620    39x              $strand->halted = true;
+   621    39x              $strand->cancelled = true;
    622
+   623    39x              if ($strand->fiber instanceof Fiber) {
+   624    39x                  $fibers[spl_object_id($strand->fiber)] = $strand;
    625                     }
    626
+   627    39x              for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   628    30x                  $frame->closed = true;
+   629    30x                  $frame->cancelled = true;
    630
+   631    30x                  if ($frame->slot >= 0) {
+   632     1x                      $this->timers?->clear($frame);
    633                         }
    634
+   635    30x                  $child = $frame->firstChild;
+   636    30x                  $frame->firstChild = null;
    637
+   638    30x                  while ($child instanceof Strand) {
+   639    28x                      $next = $child->nextSibling;
+   640    28x                      $this->forget($child);
+   641    28x                      $strands[] = $child;
+   642    28x                      $child = $next;
    643                         }
    644                     }
    645                 }
    646
+   647    39x          $running = self::$current;
+   648    39x          $dying = self::$dying;
    649
    650                 try {
+   651    39x              foreach (array_reverse($fibers, true) as $id => $strand) {
+   652    39x                  self::$current = $strand;
+   653    39x                  self::$dying = $id;
+   654    39x                  $strand->fiber = null;
    655                     }
    656                 } finally {
+   657    39x              self::$current = $running;
+   658    39x              self::$dying = $dying;
    659                 }
    660             }
    661
+   662    33x      private function forget(Strand $strand): void
    663             {
+   664    33x          if ($strand->state === Strand::READY && !$strand->done && !$strand->fiber instanceof Fiber) {
+   665     5x              --self::$unstarted;
    666                 }
    667
+   668    33x          $this->detach($strand);
+   669    33x          $strand->previousSibling = null;
+   670    33x          $strand->nextSibling = null;
+   671    33x          $strand->failure = null;
+   672    33x          $strand->error ??= new Cancelled();
+   673    33x          $strand->finish();
    674             }
    675
+   676    33x      private function detach(Strand $strand): void
    677             {
+   678    33x          $strand->queue?->remove($strand);
    679
+   680    33x          if ($strand->slot >= 0) {
+   681    25x              $this->timers?->clear($strand);
    682                 }
    683
+   684    33x          $stream = $strand->stream;
    685
+   686    33x          if ($stream !== null) {
+   687     3x              $strand->stream = null;
+   688     3x              $this->driver?->unwatch($stream, $strand->writing, $strand);
    689                 }
    690
+   691    33x          $strand->state = Strand::RUNNING;
    692             }
    693
+   694   282x      private function step(Strand $strand): void
    695             {
+   696   282x          if ($strand->done) {
+   697     3x              return;
    698                 }
    699
+   700   282x          $previous = self::$current;
+   701   282x          self::$current = $strand;
+   702   282x          $this->budget = self::BUDGET;
    703
    704                 try {
+   705   282x              $fiber = $strand->fiber;
    706
+   707   282x              if ($fiber instanceof Fiber) {
+   708   246x                  $fiber->resume();
    709                     } else {
+   710   282x                  --self::$unstarted;
    711
+   712   282x                  if (self::$spare !== []) {
+   713   263x                      $fiber = array_pop(self::$spare);
+   714   263x                      $strand->fiber = $fiber;
+   715   263x                      $fiber->resume($strand);
    716                         } else {
+   717    64x                      $this->launch($strand);
    718                         }
    719                     }
    720                 } finally {
+   721   282x              self::$current = $previous;
    722                 }
    723
+   724   282x          if ($strand->done) {
+   725   274x              if (self::$idle) {
+   726   274x                  self::$idle = false;
+   727   274x                  $fiber = $strand->fiber;
+   728   274x                  $strand->fiber = null;
    729
+   730   274x                  if ($fiber instanceof Fiber && count(self::$spare) < self::SPARE) {
+   731   274x                      self::$spare[] = $fiber;
    732                         }
+   733     6x              } elseif ($strand->fiber instanceof Fiber) {
+   734     4x                  unset($fiber);
+   735     4x                  $this->detach($strand);
+   736     4x                  $this->release($strand);
    737                     }
+   738   249x          } elseif ($strand->state === Strand::RUNNING) {
+   739    23x              unset($fiber);
+   740    23x              $work = new ReflectionFunction($strand->work);
+   741    23x              $strand->error = new ForeignSuspension((string) $work->getFileName(), (int) $work->getStartLine());
+   742    23x              $this->release($strand);
+   743    23x              $strand->end();
    744                 }
    745             }
    746
+   747    15x      private function stalled(Strand $strand, int $elapsed): void
    748             {
+   749    15x          $work = new ReflectionFunction($strand->work);
+   750    15x          $this->log(LogLevel::WARNING, 'A task ran for {seconds} seconds without suspending; its closure is defined at {file}:{line}.', [
+   751    15x              'seconds' => (float) $elapsed / 1e9,
+   752    15x              'file' => (string) $work->getFileName(),
+   753    15x              'line' => (int) $work->getStartLine(),
+   754    15x          ]);
    755             }
    756
+   757    27x      private function report(): void
    758             {
+   759    27x          $pending = $this->pending;
+   760    27x          $this->pending = [];
    761
+   762    27x          foreach ($pending as [$logger, $level, $message, $context]) {
    763                     try {
+   764    27x                  $logger->log($level, $message, $context);
+   765     5x              } catch (Throwable) {
    766                     }
    767                 }
    768             }
    769
    770             /** @param array<string, mixed> $context */
+   771   200x      private function log(string $level, string $message, array $context): void
    772             {
    773                 try {
+   774   200x              $this->logger?->log($level, $message, $context);
+   775     4x          } catch (Throwable) {
    776                 }
    777             }
    778
+   779    21x      private static function admit(): void
    780             {
+   781    21x          self::$cap = self::$capacity ??= self::capacity();
+   782    21x          $fibers = self::$alive - count(self::$spare) + self::$unstarted;
    783
+   784    21x          if ($fibers >= self::$cap) {
+   785    11x              throw new FiberLimit($fibers);
    786                 }
    787             }
    788
+   789    64x      private function launch(Strand $strand): void
    790             {
+   791    64x          $fiber = new Fiber(self::$worker ??= self::worker());
+   792    64x          $strand->fiber = $fiber;
+   793    64x          ++self::$alive;
    794
    795                 try {
+   796    64x              $fiber->start($strand);
+   797     2x          } catch (Exception $exception) {
+   798     2x              --self::$alive;
+   799     2x              $strand->fiber = null;
+   800     2x              $strand->error = str_starts_with($exception->getMessage(), 'Fiber stack allocate failed') ? new FiberLimit(self::$alive + self::$unstarted) : $exception;
+   801     2x              $strand->end();
    802                 }
    803             }
    804
+   805    21x      private static function capacity(): int
    806             {
+   807    21x          $raw = @file_get_contents(self::$mappings);
+   808    21x          $raw = is_string($raw) ? trim($raw) : '';
    809
+   810    21x          if (preg_match('/^[0-9]{1,15}$/', $raw) !== 1 || (int) $raw < 1) {
+   811     6x              return PHP_INT_MAX;
    812                 }
    813
+   814    15x          return intdiv((int) $raw * 7, 16);
    815             }
    816
    817             /** @internal */
+   818    22x      public static function probe(string $mappings = self::MAPPINGS, int $threshold = self::PROBE): void
    819             {
+   820    22x          self::$mappings = $mappings;
+   821    22x          self::$capacity = null;
+   822    22x          self::$cap = $threshold;
    823             }
    824
+   825   282x      private static function worker(): Closure
    826             {
+   827     1x          return static function (Strand $strand): void {
    828                     try {
    829                         for (;;) {
+   830   282x                      $strand->run();
+   831   275x                      unset($strand);
+   832   275x                      self::$idle = true;
    833
    834                             try {
    835                                 /** @var Strand $strand */
+   836   280x                          $strand = Fiber::suspend();
+   837    46x                      } catch (FiberError) {
+   838    10x                          self::$idle = false;
    839
+   840   282x                          return;
    841                             }
    842                         }
    843                     } finally {
+   844    67x                  --self::$alive;
    845                     }
+   846     1x          };
    847             }
    848
+   849   226x      private function schedule(Strand $strand): void
    850             {
+   851   226x          $strand->queue?->remove($strand);
    852
+   853   226x          if ($strand->slot >= 0) {
+   854    67x              $this->timers?->clear($strand);
    855                 }
    856
+   857   226x          $stream = $strand->stream;
    858
+   859   226x          if ($stream !== null) {
+   860    10x              $strand->stream = null;
+   861    10x              $this->driver?->unwatch($stream, $strand->writing, $strand);
    862                 }
    863
+   864   226x          $strand->state = Strand::READY;
+   865   226x          $this->ready[] = $strand;
    866             }
    867
+   868    43x      private function poll(?int $timeout): void
    869             {
+   870    43x          foreach ($this->driver()->wait($timeout) as $waiter) {
+   871    27x              if ($waiter instanceof Strand) {
+   872    23x                  $waiter->stream = null;
+   873    23x                  $this->wake($waiter);
+   874     5x              } elseif ($waiter instanceof Closure) {
+   875     5x                  $waiter();
    876                     }
    877                 }
    878             }
    879
+   880    52x      private function driver(): Driver
    881             {
+   882    52x          return $this->driver ??= Drivers::make($this->backend);
    883             }
    884
+   885   141x      private function now(): int
    886             {
+   887   141x          if (!$this->virtual instanceof VirtualClock) {
+   888    31x              return hrtime(true);
    889                 }
    890
+   891   111x          return (self::microseconds($this->virtual->now()) - $this->origin) * 1_000;
    892             }
    893
+   894   138x      private static function microseconds(DateTimeInterface $time): int
    895             {
+   896   138x          return $time->getTimestamp() * 1_000_000 + (int) $time->format('u');
    897             }
    898         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
