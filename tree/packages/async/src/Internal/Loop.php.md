[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Loop.php`

# `packages/async/src/Internal/Loop.php`

**100.0%** of lines covered: 432 of 432.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/async/src/Internal/Loop.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
     23         use PsrComponents\Clock\VirtualClock;
     24         use PsrComponents\Clock\Waiting;
     25         use ReflectionFiber;
     26         use ReflectionFunction;
     27         use Throwable;
     28
     29         /** @internal */
     30         final class Loop implements Scheduler
     31         {
     32             public const int SPARE = 64;
     33
     34             public const int PROBE = 4_096;
     35
     36             public const string MAPPINGS = '/proc/sys/vm/max_map_count';
     37
     38             public const int BUDGET = 128;
     39
     40             private const int LATEST = 9_223_372_036_854_775_000;
     41
     42             private const string STALLED = 'A task ran for {seconds} seconds without suspending; its closure is defined at {file}:{line}.';
     43
     44             private static ?Strand $current = null;
     45
     46             private static ?self $default = null;
     47
     48             private static int $dying = 0;
     49
     50             /**
     51              * @psalm-var list<Fiber>
     52              * @phpstan-var list<Fiber<mixed, mixed, mixed, mixed>>
     53              */
     54             private static array $spare = [];
     55
     56             private static int $alive = 0;
     57
     58             private static int $unstarted = 0;
     59
     60             private static int $cap = self::PROBE;
     61
     62             private static ?int $capacity = null;
     63
     64             private static string $mappings = self::MAPPINGS;
     65
     66             private static ?Closure $worker = null;
     67
     68             private static bool $idle = false;
     69
     70             /** @var list<Strand> */
     71             private array $ready = [];
     72
     73             /** @var list<array{LoggerInterface, string, string, array<string, mixed>}> */
     74             private array $pending = [];
     75
     76             private ?self $outer = null;
     77
     78             private ?Timers $timers = null;
     79
     80             private ?Timers $bounds = null;
     81
     82             private bool $driving = false;
     83
     84             private int $budget = self::BUDGET;
     85
     86             private ?Deadlock $deadlock = null;
     87
     88             private bool $announced = false;
     89
     90             private bool $measured = true;
     91
     92             private bool $nested = false;
     93
     94             private readonly ?VirtualClock $virtual;
     95
     96             private readonly int $origin;
     97
     98             public readonly Backend $backend;
     99
+   100   280x      public function __construct(
    101                 private readonly ?ClockInterface $clock,
    102                 public readonly ?LoggerInterface $logger,
    103                 public readonly int $stall,
    104                 private ?Driver $driver = null,
    105                 ?Backend $backend = null,
    106             ) {
+   107   280x          $this->backend = $backend ?? Drivers::detect();
+   108   280x          $this->virtual = $clock instanceof VirtualClock ? $clock : null;
+   109   280x          $this->origin = $this->virtual instanceof VirtualClock ? self::microseconds($this->virtual->now()) : 0;
    110             }
    111
+   112  1462x      public static function strand(): ?Strand
    113             {
+   114  1462x          $strand = self::$current;
    115
+   116  1462x          if (!$strand instanceof Strand) {
+   117  1429x              return null;
    118                 }
    119
+   120  1439x          $fiber = Fiber::getCurrent();
    121
+   122  1439x          if ($strand->fiber === $fiber) {
+   123  1434x              return $strand;
    124                 }
    125
+   126    17x          return $fiber instanceof Fiber && spl_object_id($fiber) === self::$dying ? $strand : null;
    127             }
    128
    129             /**
    130              * @template T
    131              * @param Closure(): T $call
    132              * @return T
    133              */
+   134   542x      public static function outside(Closure $call): mixed
    135             {
+   136   542x          return (self::$default ??= new self(null, null, 100_000_000))->run($call);
    137             }
    138
    139             /** @internal */
+   140    47x      public static function drain(): void
    141             {
+   142    47x          self::$spare = [];
    143             }
    144
    145             /**
    146              * @template T
    147              * @param Closure(): T $main
    148              * @return T
    149              */
+   150  1462x      public function run(Closure $main): mixed
    151             {
+   152  1462x          if ($this->driving) {
+   153     5x              $nested = new self($this->clock, $this->logger, $this->stall, backend: $this->backend);
+   154     5x              $nested->announced = true;
+   155     5x              $nested->nested = true;
    156
+   157     5x              return $nested->run($main);
    158                 }
    159
+   160  1462x          $running = self::$current;
+   161  1462x          $outer = $running instanceof Strand ? $running->loop->outer ?? $running->loop : null;
    162
+   163  1462x          if (!$this->announced) {
+   164   276x              $this->announced = true;
+   165   276x              $message = 'The async runtime uses the {backend} backend.';
+   166   276x              $context = ['backend' => strtolower($this->backend->name)];
    167
+   168   276x              if ($outer instanceof self && $this->logger instanceof LoggerInterface) {
+   169    10x                  $outer->pending[] = [$this->logger, LogLevel::DEBUG, $message, $context];
    170                     } else {
+   171   276x                  $this->log(LogLevel::DEBUG, $message, $context);
    172                     }
    173                 }
    174
+   175  1462x          if (self::$alive + self::$unstarted >= self::$cap) {
+   176     2x              self::admit();
    177                 }
    178
+   179  1462x          $root = new Strand($this, $main);
+   180  1462x          self::$current = null;
+   181  1462x          $this->measured = !$running instanceof Strand && !$this->nested;
+   182  1462x          $this->outer = $outer;
+   183  1462x          $this->driving = true;
    184
    185                 try {
+   186  1462x              Waiting::within($this, function () use ($root): void {
    187                         try {
+   188  1462x                      $this->drive($root);
+   189    18x                  } catch (Throwable $exception) {
+   190    17x                      $this->discard($root);
    191
+   192    17x                      throw $exception;
    193                         } finally {
+   194  1462x                      if (!$root->done) {
+   195     1x                          $this->discard($root);
    196                             }
    197                         }
+   198  1462x              });
    199                 } finally {
+   200  1462x              $this->outer = null;
+   201  1462x              $this->driving = false;
+   202  1462x              self::$current = $running;
    203
+   204  1462x              if ($this->pending !== []) {
+   205     3x                  $this->report();
    206                     }
    207                 }
    208
+   209  1458x          $deadlock = $this->deadlock;
    210
+   211  1458x          if ($deadlock instanceof Deadlock) {
+   212    12x              $this->deadlock = null;
    213
+   214    12x              throw $deadlock;
    215                 }
    216
+   217  1450x          if ($root->error instanceof Throwable) {
+   218   287x              throw $root->error;
    219                 }
    220
    221                 /** @var T $result */
+   222  1255x          $result = $root->result;
    223
+   224  1255x          return $result;
    225             }
    226
+   227   570x      public function start(Frame $home, Closure $work, bool $eager = false): Strand
    228             {
+   229   570x          if (self::$alive + self::$unstarted >= self::$cap) {
+   230    27x              self::admit();
    231                 }
    232
+   233   570x          ++self::$unstarted;
+   234   570x          $strand = new Strand($this, $work, $home);
+   235   570x          $first = $home->firstChild;
    236
+   237   570x          if ($first instanceof Strand) {
+   238   263x              $strand->nextSibling = $first;
+   239   263x              $first->previousSibling = $strand;
    240                 }
    241
+   242   570x          $home->firstChild = $strand;
+   243   570x          ++$home->children;
+   244   570x          $strand->halted = $home->cancelled;
+   245   570x          $strand->cancelled = $home->cancelled;
    246
+   247   570x          if ($eager) {
+   248   129x              $current = self::$current;
+   249   129x              $fiber = Fiber::getCurrent();
    250
+   251   129x              if ($fiber instanceof Fiber && $current instanceof Strand && $current->fiber === $fiber && $current->loop === $this) {
+   252   126x                  $this->lead($strand);
    253
+   254   126x                  return $strand;
    255                     }
    256                 }
    257
+   258   470x          $this->ready[] = $strand;
    259
+   260   470x          return $strand;
    261             }
    262
+   263     3x      public function inline(Strand $strand): void
    264             {
+   265     3x          --self::$unstarted;
+   266     3x          $strand->cancel();
+   267     3x          $strand->run();
    268             }
    269
+   270    30x      public function drop(Throwable $error): void
    271             {
+   272    30x          if ($this->logger instanceof LoggerInterface) {
+   273    21x              $loop = $this->outer ?? $this;
+   274    21x              $loop->pending[] = [$this->logger, LogLevel::WARNING, 'A scope dropped {class} while it unwound: {message}', [
+   275    21x                  'class' => $error::class,
+   276    21x                  'message' => $error->getMessage(),
+   277    21x                  'exception' => $error,
+   278    21x              ]];
    279                 }
    280             }
    281
+   282  1257x      public function park(?Queue $queue = null, ?int $nanoseconds = null): mixed
    283             {
+   284  1257x          $strand = self::$current ?? throw new LogicException('Only a running task can park; call park() from inside Runtime::run().');
    285
+   286  1257x          if ($strand->cancelled) {
+   287     2x              throw new Cancelled();
    288                 }
    289
+   290  1257x          if ($strand->deadlines > 0) {
+   291     8x              $this->arm($strand);
    292                 }
    293
+   294  1257x          if ($nanoseconds !== null) {
+   295  1023x              $timers = $this->virtual instanceof VirtualClock ? ($this->bounds ??= new Timers()) : ($this->timers ??= new Timers());
+   296  1023x              $timers->set($strand, self::after(hrtime(true), $nanoseconds));
    297                 }
    298
+   299  1257x          $queue?->push($strand);
+   300  1257x          $strand->state = Strand::WAITING;
+   301  1257x          Fiber::suspend();
+   302  1236x          $strand->state = Strand::RUNNING;
+   303  1236x          $failure = $strand->failure;
    304
+   305  1236x          if ($failure instanceof Throwable) {
+   306   217x              $strand->failure = null;
    307
+   308   217x              throw $failure;
    309                 }
    310
    311                 try {
+   312  1176x              return $strand->value;
    313                 } finally {
+   314  1176x              $strand->value = null;
    315                 }
    316             }
    317
+   318   324x      public function join(Strand $strand): void
    319             {
+   320   324x          if ($strand->deadlines > 0) {
+   321     7x              $this->arm($strand);
    322                 }
    323
+   324   324x          $strand->state = Strand::WAITING;
+   325   324x          Fiber::suspend();
+   326   323x          $strand->state = Strand::RUNNING;
    327             }
    328
+   329  1306x      public function wake(Strand $strand, mixed $value = null): void
    330             {
+   331  1306x          if ($strand->state === Strand::WAITING) {
+   332  1305x              $strand->value = $value;
+   333  1305x              $this->schedule($strand);
    334                 }
    335             }
    336
+   337     3x      public function fail(Strand $strand, Throwable $error): void
    338             {
+   339     3x          if ($strand->state === Strand::WAITING) {
+   340     3x              $strand->failure = $error;
+   341     3x              $this->schedule($strand);
    342                 }
    343             }
    344
+   345   309x      public function interrupt(Strand $strand): void
    346             {
+   347   309x          $state = $strand->state;
    348
+   349   309x          if ($state === Strand::WAITING) {
+   350   220x              $strand->failure = new Cancelled();
+   351   220x              $this->schedule($strand);
+   352   103x          } elseif ($state === Strand::PASSING) {
+   353    34x              $strand->failure = new Cancelled();
    354                 }
    355             }
    356
+   357    44x      public function deadline(Frame $frame, int $nanoseconds): void
    358             {
+   359    44x          $frame->due = self::after($this->virtual instanceof VirtualClock ? $this->now() : hrtime(true), $nanoseconds);
+   360    44x          $frame->pending = true;
+   361    44x          ++$frame->owner->deadlines;
    362             }
    363
+   364    18x      public function clear(Waiter $waiter): void
    365             {
+   366    18x          $this->timers?->clear($waiter);
    367             }
    368
+   369    36x      public function tick(): void
    370             {
+   371    36x          if (--$this->budget > 0) {
+   372    36x              return;
    373                 }
    374
+   375     9x          $this->pass();
    376             }
    377
    378             #[Override]
+   379   304x      public function sleep(float|int $seconds): void
    380             {
+   381   304x          $nanoseconds = Options::nanoseconds('seconds', $seconds);
+   382   299x          $strand = self::$current ?? throw new LogicException('Only a running task can sleep on the loop; call it from inside Runtime::run().');
    383
+   384   299x          if ($strand->cancelled) {
+   385    10x              throw new Cancelled();
    386                 }
    387
+   388   298x          $this->virtual?->record($seconds);
    389
+   390   298x          if ($nanoseconds === 0) {
+   391     7x              $this->pass();
    392
+   393     6x              return;
    394                 }
    395
+   396   294x          if ($strand->deadlines > 0) {
+   397    23x              $this->arm($strand);
    398                 }
    399
+   400   294x          ($this->timers ??= new Timers())->set($strand, self::after($this->now(), $nanoseconds));
+   401   294x          $this->park();
    402             }
    403
    404             #[Override]
+   405   260x      public function pass(): void
    406             {
+   407   260x          $strand = self::$current ?? throw new LogicException('Only a running task can pass; call it from inside Runtime::run().');
    408
+   409   260x          if ($strand->cancelled) {
+   410     9x              throw new Cancelled();
    411                 }
    412
+   413   256x          if ($strand->deadlines > 0) {
+   414     5x              $this->arm($strand);
    415                 }
    416
+   417   256x          $strand->state = Strand::PASSING;
+   418   256x          $this->ready[] = $strand;
+   419   256x          Fiber::suspend();
+   420   255x          $strand->state = Strand::RUNNING;
+   421   255x          $failure = $strand->failure;
    422
+   423   255x          if ($failure instanceof Throwable) {
+   424    34x              $strand->failure = null;
    425
+   426    34x              throw $failure;
    427                 }
    428             }
    429
    430             /** @param resource $stream */
+   431  1034x      public function ready(mixed $stream, bool $write, ?int $nanoseconds = null, ?Queue $or = null): bool
    432             {
+   433  1034x          $strand = self::$current ?? throw new LogicException('Only a running task can wait for a stream; call it from inside Runtime::run().');
+   434  1034x          $driver = $this->driver();
+   435  1034x          $driver->watch($stream, $write, $strand);
    436
+   437  1030x          if ($strand->cancelled) {
+   438     3x              $driver->unwatch($stream, $write, $strand);
    439
+   440     3x              throw new Cancelled();
    441                 }
    442
+   443  1029x          $strand->stream = $stream;
+   444  1029x          $strand->writing = $write;
    445
+   446  1029x          return $this->park($or, $nanoseconds) === true;
    447             }
    448
    449             /** @param resource $stream */
+   450     3x      public function callback(mixed $stream, bool $write, Closure $callback): void
    451             {
+   452     3x          $this->driver()->watch($stream, $write, $callback);
    453             }
    454
    455             /**
    456              * @psalm-param Fiber $fiber
    457              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    458              */
    459             #[Override]
+   460     9x      public function owns(Fiber $fiber): bool
    461             {
+   462     9x          $strand = self::$current;
    463
+   464     9x          return $strand instanceof Strand && $strand->loop === $this && ($strand->fiber === $fiber || spl_object_id($fiber) === self::$dying);
    465             }
    466
+   467  1462x      private function drive(Strand $root): void
    468             {
+   469  1462x          ++self::$unstarted;
+   470  1462x          $timed = $this->logger instanceof LoggerInterface && $this->measured;
    471
+   472  1462x          for ($first = true; ; $first = false) {
+   473  1462x              if ($first) {
+   474  1462x                  $began = $timed ? hrtime(true) : 0;
+   475  1462x                  $this->step($root);
    476
+   477  1462x                  if ($timed && ($elapsed = hrtime(true) - $began) > $this->stall) {
+   478    14x                      $this->stalled($root, $elapsed);
    479                         }
    480
+   481  1462x                  if ($this->pending !== []) {
+   482    12x                      $this->report();
    483                         }
    484                     } else {
+   485  1362x                  $ready = $this->ready;
+   486  1362x                  $this->ready = [];
    487
+   488  1362x                  if (!$timed) {
+   489  1339x                      foreach ($ready as $strand) {
+   490  1338x                          $this->step($strand);
    491
+   492  1338x                          if ($this->pending !== []) {
+   493     1x                              $this->report();
    494                                 }
    495                             }
    496                         } else {
+   497    28x                      foreach ($ready as $strand) {
+   498    28x                          $began = hrtime(true);
+   499    28x                          $this->step($strand);
+   500    28x                          $elapsed = hrtime(true) - $began;
    501
+   502    28x                          if ($elapsed > $this->stall) {
+   503     4x                              $this->stalled($strand, $elapsed);
    504                                 }
    505
+   506    28x                          if ($this->pending !== []) {
+   507    14x                              $this->report();
    508                                 }
    509                             }
    510                         }
    511                     }
    512
+   513  1462x              if ($root->done) {
+   514  1458x                  $this->ready = [];
    515
+   516  1458x                  if ($this->driver instanceof Driver && $this->driver->watching() > 0) {
+   517     3x                      $this->driver = null;
    518                         }
    519
+   520  1458x                  break;
    521                     }
    522
+   523  1363x              $due = null;
+   524  1363x              $now = 0;
+   525  1363x              $late = [];
+   526  1363x              $timers = $this->timers;
    527
+   528  1363x              if ($timers instanceof Timers && ($due = $timers->due()) !== null) {
+   529  1170x                  $now = $this->virtual instanceof VirtualClock ? $this->now() : hrtime(true);
    530
+   531  1164x                  if ($due <= $now) {
+   532   343x                      while (($waiter = $timers->take($now)) instanceof Waiter) {
+   533   343x                          if ($waiter instanceof Strand) {
+   534   319x                              if ($waiter->stream === null) {
+   535   262x                                  $this->wake($waiter);
    536                                     } else {
+   537    98x                                  $late[] = $waiter;
    538                                     }
+   539    25x                          } elseif ($waiter instanceof Frame) {
+   540    25x                              $waiter->expire();
    541                                 }
    542                             }
    543
+   544   343x                      $due = $timers->due();
    545                         }
    546                     }
    547
+   548  1362x              $bounds = $this->bounds;
    549
+   550  1362x              if ($bounds instanceof Timers && $bounds->count() > 0) {
+   551     7x                  $real = hrtime(true);
    552
+   553     7x                  while (($waiter = $bounds->take($real)) instanceof Strand) {
+   554     6x                      if ($waiter->stream === null) {
+   555     3x                          $this->wake($waiter);
    556                             } else {
+   557     3x                          $late[] = $waiter;
    558                             }
    559                         }
    560                     }
    561
+   562  1362x              if ($late !== []) {
+   563   101x                  $this->poll(0);
    564
+   565   101x                  foreach ($late as $waiter) {
+   566   101x                      $this->wake($waiter);
    567                         }
    568
+   569   101x                  continue;
    570                     }
    571
+   572  1360x              $watching = $this->driver instanceof Driver && $this->driver->watching() > 0;
    573
+   574  1360x              if ($this->ready !== []) {
+   575   620x                  if ($watching) {
+   576   206x                      $this->poll(0);
    577                         }
    578
+   579   620x                  continue;
    580                     }
    581
+   582  1159x              if ($this->virtual instanceof VirtualClock) {
+   583   109x                  if (!$watching && $due !== null) {
+   584    87x                      $microseconds = intdiv($due - $now + 999, 1_000);
+   585    87x                      $this->virtual->advance(intdiv($microseconds, 1_000_000));
+   586    87x                      $this->virtual->advance(($microseconds % 1_000_000) / 1_000_000);
    587
+   588    87x                      continue;
    589                         }
    590
+   591    28x                  $due = $bounds?->due();
+   592    28x                  $now = hrtime(true);
    593                     }
    594
+   595  1079x              if ($due !== null) {
+   596  1038x                  $this->poll(max(0, $due - $now));
+   597    47x              } elseif ($watching) {
+   598    32x                  $this->poll(null);
+   599    17x              } elseif ($this->deadlock instanceof Deadlock) {
+   600     5x                  throw $this->deadlock;
    601                     } else {
+   602    17x                  $this->deadlock = $this->deadlocked($root);
    603                     }
    604                 }
    605             }
    606
+   607  1196x      private static function after(int $now, int $nanoseconds): int
    608             {
+   609  1196x          return $nanoseconds < self::LATEST - $now ? $now + $nanoseconds : self::LATEST;
    610             }
    611
+   612    42x      private function arm(Strand $strand): void
    613             {
+   614    42x          $frames = [];
    615
+   616    42x          for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   617    42x              if ($frame->pending) {
+   618    42x                  $frame->pending = false;
+   619    42x                  $frames[] = $frame;
    620                     }
    621                 }
    622
+   623    42x          $strand->deadlines = 0;
+   624    42x          $timers = $this->timers ??= new Timers();
    625
+   626    42x          for ($index = count($frames) - 1; $index >= 0; --$index) {
+   627    42x              $timers->set($frames[$index], $frames[$index]->due);
    628                 }
    629             }
    630
+   631    18x      private function discard(Strand $root): void
    632             {
+   633    18x          $this->forget($root);
+   634    18x          $this->release($root);
+   635    18x          $this->ready = [];
+   636    18x          $this->timers = null;
+   637    18x          $this->bounds = null;
+   638    18x          $this->driver = null;
+   639    18x          $this->deadlock = null;
    640             }
    641
+   642    17x      private function deadlocked(Strand $root): Deadlock
    643             {
+   644    17x          $waiting = [];
+   645    17x          $strands = [$root];
    646
+   647    17x          while (($strand = array_pop($strands)) instanceof Strand) {
+   648    17x              if ($strand->fiber instanceof Fiber) {
+   649    17x                  $waiting[] = self::where($strand->fiber);
    650                     }
    651
+   652    17x              for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   653     7x                  for ($child = $frame->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
+   654     7x                      $strands[] = $child;
    655                         }
    656                     }
    657                 }
    658
+   659    17x          $root->cancel();
    660
+   661    17x          return new Deadlock($waiting);
    662             }
    663
    664             /**
    665              * @psalm-param Fiber $fiber
    666              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    667              */
+   668    17x      private static function where(Fiber $fiber): string
    669             {
+   670    17x          $source = dirname(__DIR__) . DIRECTORY_SEPARATOR;
+   671    17x          $innermost = null;
    672
+   673    17x          foreach (new ReflectionFiber($fiber)->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) {
+   674    17x              if (!is_array($call) || !isset($call['file'], $call['line']) || !is_string($call['file']) || !is_int($call['line'])) {
+   675     5x                  continue;
    676                     }
    677
+   678    17x              $where = $call['file'] . ':' . $call['line'];
    679
+   680    17x              if (!str_starts_with($where, $source)) {
+   681    15x                  return $where;
    682                     }
    683
+   684    17x              $innermost ??= $where;
    685                 }
    686
+   687     5x          return $innermost ?? 'an unknown place';
    688             }
    689
+   690    58x      private function release(Strand $from): void
    691             {
+   692    58x          $strands = [$from];
+   693    58x          $fibers = [];
    694
+   695    58x          while (($strand = array_pop($strands)) instanceof Strand) {
+   696    58x              $strand->halted = true;
+   697    58x              $strand->cancelled = true;
    698
+   699    58x              if ($strand->fiber instanceof Fiber) {
+   700    58x                  $fibers[spl_object_id($strand->fiber)] = $strand;
    701                     }
    702
+   703    58x              for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   704    42x                  $frame->closed = true;
+   705    42x                  $frame->cancelled = true;
    706
+   707    42x                  if ($frame->slot >= 0) {
+   708     1x                      $this->timers?->clear($frame);
    709                         }
    710
+   711    42x                  $child = $frame->firstChild;
+   712    42x                  $frame->firstChild = null;
    713
+   714    42x                  while ($child instanceof Strand) {
+   715    39x                      $next = $child->nextSibling;
+   716    39x                      $this->forget($child);
+   717    39x                      $strands[] = $child;
+   718    39x                      $child = $next;
    719                         }
    720                     }
    721                 }
    722
+   723    58x          $running = self::$current;
+   724    58x          $dying = self::$dying;
    725
    726                 try {
+   727    58x              foreach (array_reverse($fibers, true) as $id => $strand) {
+   728    58x                  self::$current = $strand;
+   729    58x                  self::$dying = $id;
+   730    58x                  $strand->fiber = null;
    731                     }
    732                 } finally {
+   733    58x              self::$current = $running;
+   734    58x              self::$dying = $dying;
    735                 }
    736             }
    737
+   738    44x      private function forget(Strand $strand): void
    739             {
+   740    44x          if ($strand->state === Strand::READY && !$strand->done && !$strand->fiber instanceof Fiber) {
+   741     5x              --self::$unstarted;
    742                 }
    743
+   744    44x          $this->detach($strand);
+   745    44x          $strand->previousSibling = null;
+   746    44x          $strand->nextSibling = null;
+   747    44x          $strand->failure = null;
+   748    44x          $strand->error ??= new Cancelled();
+   749    44x          $strand->finish();
    750             }
    751
+   752    44x      private function detach(Strand $strand): void
    753             {
+   754    44x          $strand->queue?->remove($strand);
    755
+   756    44x          if ($strand->slot >= 0) {
+   757    36x              if ($this->bounds instanceof Timers) {
+   758     1x                  $this->disarm($strand);
    759                     } else {
+   760    35x                  $this->timers?->clear($strand);
    761                     }
    762                 }
    763
+   764    44x          $stream = $strand->stream;
    765
+   766    44x          if ($stream !== null) {
+   767    11x              $strand->stream = null;
+   768    11x              $this->driver?->unwatch($stream, $strand->writing, $strand);
    769                 }
    770
+   771    44x          $strand->state = Strand::RUNNING;
    772             }
    773
+   774  1462x      private function step(Strand $strand): void
    775             {
+   776  1462x          if ($strand->done) {
+   777     3x              return;
    778                 }
    779
+   780  1462x          $previous = self::$current;
+   781  1462x          self::$current = $strand;
+   782  1462x          $this->budget = self::BUDGET;
    783
    784                 try {
+   785  1462x              $fiber = $strand->fiber;
    786
+   787  1462x              if ($fiber instanceof Fiber) {
+   788  1361x                  $fiber->resume();
    789                     } else {
+   790  1462x                  --self::$unstarted;
    791
+   792  1462x                  if (self::$spare !== []) {
+   793  1436x                      $fiber = array_pop(self::$spare);
+   794  1436x                      $strand->fiber = $fiber;
+   795  1436x                      $fiber->resume($strand);
    796                         } else {
+   797    74x                      $this->launch($strand);
    798                         }
    799                     }
    800                 } finally {
+   801  1462x              self::$current = $previous;
    802                 }
    803
+   804  1462x          if ($strand->done) {
+   805  1444x              if (self::$idle) {
+   806  1444x                  self::$idle = false;
+   807  1444x                  $fiber = $strand->fiber;
+   808  1444x                  $strand->fiber = null;
    809
+   810  1444x                  if ($fiber instanceof Fiber && count(self::$spare) < self::SPARE) {
+   811  1444x                      self::$spare[] = $fiber;
    812                         }
+   813     6x              } elseif ($strand->fiber instanceof Fiber) {
+   814     4x                  unset($fiber);
+   815     4x                  $this->detach($strand);
+   816     4x                  $this->release($strand);
    817                     }
+   818  1368x          } elseif ($strand->state === Strand::RUNNING) {
+   819    42x              unset($fiber);
+   820    42x              $work = new ReflectionFunction($strand->work);
+   821    42x              $strand->error = new ForeignSuspension((string) $work->getFileName(), (int) $work->getStartLine());
+   822    42x              $this->release($strand);
+   823    42x              $strand->end();
    824                 }
    825             }
    826
+   827   126x      private function lead(Strand $strand): void
    828             {
+   829   126x          $budget = $this->budget;
+   830   126x          $timed = $this->measured && $this->logger instanceof LoggerInterface;
+   831   126x          $began = $timed ? hrtime(true) : 0;
    832
    833                 try {
+   834   126x              $this->step($strand);
    835                 } finally {
+   836   126x              $this->budget = $budget;
    837                 }
    838
+   839   126x          if ($timed && ($elapsed = hrtime(true) - $began) > $this->stall) {
+   840     2x              $this->pending[] = [$this->logger, LogLevel::WARNING, self::STALLED, self::stall($strand, $elapsed)];
    841                 }
    842             }
    843
+   844    18x      private function stalled(Strand $strand, int $elapsed): void
    845             {
+   846    18x          $this->log(LogLevel::WARNING, self::STALLED, self::stall($strand, $elapsed));
    847             }
    848
    849             /** @return array{seconds: float, file: string, line: int} */
+   850    18x      private static function stall(Strand $strand, int $elapsed): array
    851             {
+   852    18x          $work = new ReflectionFunction($strand->work);
    853
+   854    18x          return [
+   855    18x              'seconds' => (float) $elapsed / 1e9,
+   856    18x              'file' => (string) $work->getFileName(),
+   857    18x              'line' => (int) $work->getStartLine(),
+   858    18x          ];
    859             }
    860
+   861    30x      private function report(): void
    862             {
+   863    30x          $pending = $this->pending;
+   864    30x          $this->pending = [];
    865
+   866    30x          foreach ($pending as [$logger, $level, $message, $context]) {
    867                     try {
+   868    30x                  $logger->log($level, $message, $context);
+   869     5x              } catch (Throwable) {
    870                     }
    871                 }
    872             }
    873
    874             /** @param array<string, mixed> $context */
+   875   277x      private function log(string $level, string $message, array $context): void
    876             {
    877                 try {
+   878   277x              $this->logger?->log($level, $message, $context);
+   879     4x          } catch (Throwable) {
    880                 }
    881             }
    882
+   883    27x      private static function admit(): void
    884             {
+   885    27x          self::$cap = self::$capacity ??= self::capacity();
+   886    27x          $fibers = self::$alive - count(self::$spare) + self::$unstarted;
    887
+   888    27x          if ($fibers >= self::$cap) {
+   889    14x              throw new FiberLimit($fibers);
    890                 }
    891             }
    892
+   893    74x      private function launch(Strand $strand): void
    894             {
+   895    74x          $fiber = new Fiber(self::$worker ??= self::worker());
+   896    74x          $strand->fiber = $fiber;
+   897    74x          ++self::$alive;
    898
    899                 try {
+   900    74x              $fiber->start($strand);
+   901     2x          } catch (Exception $exception) {
+   902     2x              --self::$alive;
+   903     2x              $strand->fiber = null;
+   904     2x              $strand->error = str_starts_with($exception->getMessage(), 'Fiber stack allocate failed') ? new FiberLimit(self::$alive + self::$unstarted) : $exception;
+   905     2x              $strand->end();
    906                 }
    907             }
    908
+   909    27x      private static function capacity(): int
    910             {
+   911    27x          $raw = @file_get_contents(self::$mappings);
+   912    27x          $raw = is_string($raw) ? trim($raw) : '';
    913
+   914    27x          if (preg_match('/^[0-9]{1,15}$/', $raw) !== 1 || (int) $raw < 1) {
+   915     6x              return PHP_INT_MAX;
    916                 }
    917
+   918    21x          return intdiv((int) $raw * 7, 16);
    919             }
    920
    921             /** @internal */
+   922    32x      public static function probe(string $mappings = self::MAPPINGS, int $threshold = self::PROBE): void
    923             {
+   924    32x          self::$mappings = $mappings;
+   925    32x          self::$capacity = null;
+   926    32x          self::$cap = $threshold;
    927             }
    928
+   929  1462x      private static function worker(): Closure
    930             {
+   931     1x          return static function (Strand $strand): void {
    932                     try {
    933                         for (;;) {
+   934  1462x                      $strand->run();
+   935  1445x                      unset($strand);
+   936  1445x                      self::$idle = true;
    937
    938                             try {
    939                                 /** @var Strand $strand */
+   940  1460x                          $strand = Fiber::suspend();
+   941    56x                      } catch (FiberError) {
+   942    10x                          self::$idle = false;
    943
+   944  1462x                          return;
    945                             }
    946                         }
    947                     } finally {
+   948    95x                  --self::$alive;
    949                     }
+   950     1x          };
    951             }
    952
+   953  1336x      private function schedule(Strand $strand): void
    954             {
+   955  1336x          $strand->queue?->remove($strand);
    956
+   957  1336x          if ($strand->slot >= 0) {
+   958  1070x              if ($this->bounds instanceof Timers) {
+   959     2x                  $this->disarm($strand);
    960                     } else {
+   961  1068x                  $this->timers?->clear($strand);
    962                     }
    963                 }
    964
+   965  1336x          $stream = $strand->stream;
    966
+   967  1336x          if ($stream !== null) {
+   968   206x              $strand->stream = null;
+   969   206x              $this->driver?->unwatch($stream, $strand->writing, $strand);
    970                 }
    971
+   972  1336x          $strand->state = Strand::READY;
+   973  1336x          $this->ready[] = $strand;
    974             }
    975
+   976     3x      private function disarm(Strand $strand): void
    977             {
+   978     3x          $bounds = $this->bounds;
    979
+   980     3x          if ($bounds instanceof Timers && $bounds->holds($strand)) {
+   981     2x              $bounds->clear($strand);
    982                 } else {
+   983     2x              $this->timers?->clear($strand);
    984                 }
    985             }
    986
+   987  1074x      private function poll(?int $timeout): void
    988             {
+   989  1074x          foreach ($this->driver()->wait($timeout) as $waiter) {
+   990   998x              if ($waiter instanceof Strand) {
+   991   994x                  $waiter->stream = null;
+   992   994x                  $this->wake($waiter, true);
+   993     5x              } elseif ($waiter instanceof Closure) {
+   994     5x                  $waiter();
    995                     }
    996                 }
    997             }
    998
+   999  1090x      private function driver(): Driver
   1000             {
+  1001  1090x          return $this->driver ??= Drivers::make($this->backend);
   1002             }
   1003
+  1004   301x      private function now(): int
   1005             {
+  1006   301x          if (!$this->virtual instanceof VirtualClock) {
+  1007   179x              return hrtime(true);
   1008                 }
   1009
+  1010   123x          return (self::microseconds($this->virtual->now()) - $this->origin) * 1_000;
   1011             }
   1012
+  1013   154x      private static function microseconds(DateTimeInterface $time): int
   1014             {
+  1015   154x          return $time->getTimestamp() * 1_000_000 + (int) $time->format('u');
   1016             }
   1017         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
