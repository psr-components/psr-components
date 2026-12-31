[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Loop.php`

# `packages/async/src/Internal/Loop.php`

**100.0%** of lines covered: 451 of 451.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Internal/Loop.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | no change | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |
| 2026-12-29 | no change | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |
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
     32             public const int SPARE = 512;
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
     84             public int $budget = self::BUDGET;
     85
     86             private ?Deadlock $deadlock = null;
     87
     88             public int $signals = 0;
     89
     90             private bool $announced = false;
     91
     92             private bool $measured = true;
     93
     94             private bool $nested = false;
     95
     96             private readonly ?VirtualClock $virtual;
     97
     98             private readonly int $origin;
     99
    100             public readonly Backend $backend;
    101
+   102  2075x      public function __construct(
    103                 private readonly ?ClockInterface $clock,
    104                 public readonly ?LoggerInterface $logger,
    105                 public readonly int $stall,
    106                 private ?Driver $driver = null,
    107                 ?Backend $backend = null,
    108             ) {
+   109  2075x          $this->backend = $backend ?? Drivers::detect();
+   110  2075x          $this->virtual = $clock instanceof VirtualClock ? $clock : null;
+   111  2075x          $this->origin = $this->virtual instanceof VirtualClock ? self::microseconds($this->virtual->now()) : 0;
    112             }
    113
+   114  3555x      public static function strand(): ?Strand
    115             {
+   116  3555x          $strand = self::$current;
    117
+   118  3555x          if (!$strand instanceof Strand) {
+   119  1749x              return null;
    120                 }
    121
+   122  3534x          $fiber = Fiber::getCurrent();
    123
+   124  3534x          if ($strand->fiber === $fiber) {
+   125  3529x              return $strand;
    126                 }
    127
+   128    18x          return $fiber instanceof Fiber && spl_object_id($fiber) === self::$dying ? $strand : null;
    129             }
    130
    131             /**
    132              * @template T
    133              * @param Closure(): T $call
    134              * @return T
    135              */
+   136   838x      public static function outside(Closure $call): mixed
    137             {
+   138   838x          return (self::$default ??= new self(null, null, 100_000_000))->run($call);
    139             }
    140
    141             /** @internal */
+   142    49x      public static function drain(): void
    143             {
+   144    49x          self::$spare = [];
    145             }
    146
    147             /**
    148              * @template T
    149              * @param Closure(): T $main
    150              * @return T
    151              */
+   152  3559x      public function run(Closure $main): mixed
    153             {
+   154  3559x          if ($this->driving) {
+   155     5x              $nested = new self($this->clock, $this->logger, $this->stall, backend: $this->backend);
+   156     5x              $nested->announced = true;
+   157     5x              $nested->nested = true;
    158
+   159     5x              return $nested->run($main);
    160                 }
    161
+   162  3559x          $running = self::$current;
+   163  3559x          $outer = $running instanceof Strand ? $running->loop->outer ?? $running->loop : null;
    164
+   165  3559x          if (!$this->announced) {
+   166  2069x              $this->announced = true;
+   167  2069x              $message = 'The async runtime uses the {backend} backend.';
+   168  2069x              $context = ['backend' => strtolower($this->backend->name)];
    169
+   170  2069x              if ($outer instanceof self && $this->logger instanceof LoggerInterface) {
+   171    10x                  $outer->pending[] = [$this->logger, LogLevel::DEBUG, $message, $context];
    172                     } else {
+   173  2069x                  $this->log(LogLevel::DEBUG, $message, $context);
    174                     }
    175                 }
    176
+   177  3559x          if (self::$alive + self::$unstarted >= self::$cap) {
+   178     2x              self::admit();
    179                 }
    180
+   181  3559x          $root = new Strand($this, $main);
+   182  3559x          self::$current = null;
+   183  3559x          $this->measured = !$running instanceof Strand && !$this->nested;
+   184  3559x          $this->outer = $outer;
+   185  3559x          $this->driving = true;
    186
    187                 try {
+   188  3559x              Waiting::within($this, function () use ($root): void {
    189                         try {
+   190  3559x                      $this->drive($root);
+   191    18x                  } catch (Throwable $exception) {
+   192    17x                      $this->discard($root);
    193
+   194    17x                      throw $exception;
    195                         } finally {
+   196  3559x                      if (!$root->done) {
+   197     1x                          $this->discard($root);
    198                             }
    199                         }
+   200  3559x              });
    201                 } finally {
+   202  3559x              $this->outer = null;
+   203  3559x              $this->driving = false;
+   204  3559x              self::$current = $running;
    205
+   206  3559x              if ($this->pending !== []) {
+   207     3x                  $this->report();
    208                     }
    209                 }
    210
+   211  3555x          $deadlock = $this->deadlock;
    212
+   213  3555x          if ($deadlock instanceof Deadlock) {
+   214    13x              $this->deadlock = null;
    215
+   216    13x              throw $deadlock;
    217                 }
    218
+   219  3546x          if ($root->error instanceof Throwable) {
+   220   318x              throw $root->error;
    221                 }
    222
    223                 /** @var T $result */
+   224  3335x          $result = $root->result;
    225
+   226  3335x          return $result;
    227             }
    228
+   229  2082x      public function start(Frame $home, Closure $work, bool $eager = false): Strand
    230             {
+   231  2082x          if (self::$alive + self::$unstarted >= self::$cap) {
+   232    27x              self::admit();
    233                 }
    234
+   235  2082x          ++self::$unstarted;
+   236  2082x          $strand = new Strand($this, $work, $home);
+   237  2082x          $first = $home->firstChild;
    238
+   239  2082x          if ($first instanceof Strand) {
+   240  1264x              $strand->nextSibling = $first;
+   241  1264x              $first->previousSibling = $strand;
    242                 }
    243
+   244  2082x          $home->firstChild = $strand;
+   245  2082x          ++$home->children;
+   246  2082x          $strand->halted = $home->cancelled;
+   247  2082x          $strand->cancelled = $home->cancelled;
    248
+   249  2082x          if ($eager) {
+   250   129x              $current = self::$current;
+   251   129x              $fiber = Fiber::getCurrent();
    252
+   253   129x              if ($fiber instanceof Fiber && $current instanceof Strand && $current->fiber === $fiber && $current->loop === $this) {
+   254   126x                  $this->lead($strand);
    255
+   256   126x                  return $strand;
    257                     }
    258                 }
    259
+   260  1992x          $this->ready[] = $strand;
    261
+   262  1992x          return $strand;
    263             }
    264
+   265     3x      public function inline(Strand $strand): void
    266             {
+   267     3x          --self::$unstarted;
+   268     3x          $strand->cancel();
+   269     3x          $strand->run();
    270             }
    271
+   272    30x      public function drop(Throwable $error): void
    273             {
+   274    30x          if ($this->logger instanceof LoggerInterface) {
+   275    21x              $loop = $this->outer ?? $this;
+   276    21x              $loop->pending[] = [$this->logger, LogLevel::WARNING, 'A scope dropped {class} while it unwound: {message}', [
+   277    21x                  'class' => $error::class,
+   278    21x                  'message' => $error->getMessage(),
+   279    21x                  'exception' => $error,
+   280    21x              ]];
    281                 }
    282             }
    283
+   284  2911x      public function park(?Queue $queue = null, ?int $nanoseconds = null): mixed
    285             {
+   286  2911x          $strand = self::$current ?? throw new LogicException('Only a running task can park; call park() from inside Runtime::run().');
    287
+   288  2911x          if ($strand->cancelled) {
+   289     3x              throw new Cancelled();
    290                 }
    291
+   292  2911x          if ($strand->deadlines > 0) {
+   293   780x              $this->arm($strand);
    294                 }
    295
+   296  2911x          if ($nanoseconds !== null) {
+   297  2513x              $timers = $this->virtual instanceof VirtualClock ? ($this->bounds ??= new Timers()) : ($this->timers ??= new Timers());
+   298  2513x              $timers->set($strand, self::after(hrtime(true), $nanoseconds));
    299                 }
    300
+   301  2911x          $queue?->push($strand);
+   302  2911x          $strand->state = Strand::WAITING;
+   303  2911x          Fiber::suspend();
+   304  2890x          $strand->state = Strand::RUNNING;
+   305  2890x          $failure = $strand->failure;
    306
+   307  2890x          if ($failure instanceof Throwable) {
+   308  1119x              $strand->failure = null;
    309
+   310  1119x              throw $failure;
    311                 }
    312
    313                 try {
+   314  2814x              return $strand->value;
    315                 } finally {
+   316  2814x              $strand->value = null;
    317                 }
    318             }
    319
+   320    69x      public function parkUntil(?Queue $queue, int $until): mixed
    321             {
+   322    69x          $strand = self::$current ?? throw new LogicException('Only a running task can park; call parkUntil() from inside Runtime::run().');
    323
+   324    69x          if (!$strand->cancelled) {
+   325    69x              ($this->timers ??= new Timers())->set($strand, $until);
    326                 }
    327
+   328    69x          return $this->park($queue);
    329             }
    330
+   331  1422x      public function join(Strand $strand): void
    332             {
+   333  1422x          if ($strand->deadlines > 0) {
+   334   112x              $this->arm($strand);
    335                 }
    336
+   337  1422x          $strand->state = Strand::WAITING;
+   338  1422x          Fiber::suspend();
+   339  1421x          $strand->state = Strand::RUNNING;
    340             }
    341
+   342  3034x      public function wake(Strand $strand, mixed $value = null): void
    343             {
+   344  3034x          if ($strand->state === Strand::WAITING) {
+   345  3033x              $strand->value = $value;
+   346  3033x              $this->schedule($strand);
    347                 }
    348             }
    349
+   350   884x      public function fail(Strand $strand, Throwable $error): void
    351             {
+   352   884x          if ($strand->state === Strand::WAITING) {
+   353    82x              $strand->failure = $error;
+   354    82x              $this->schedule($strand);
    355                 }
    356             }
    357
+   358  1263x      public function interrupt(Strand $strand): void
    359             {
+   360  1263x          $state = $strand->state;
    361
+   362  1263x          if ($state === Strand::WAITING) {
+   363  1057x              $strand->failure = new Cancelled();
+   364  1057x              $this->schedule($strand);
+   365   371x          } elseif ($state === Strand::PASSING) {
+   366    36x              $strand->failure = new Cancelled();
    367                 }
    368             }
    369
+   370  1090x      public function deadline(Frame $frame, int $nanoseconds): void
    371             {
+   372  1090x          $frame->due = self::after($this->virtual instanceof VirtualClock ? $this->now() : hrtime(true), $nanoseconds);
+   373  1090x          $frame->pending = true;
+   374  1090x          ++$frame->owner->deadlines;
    375             }
    376
+   377  1027x      public function clear(Waiter $waiter): void
    378             {
+   379  1027x          $this->timers?->clear($waiter);
    380             }
    381
+   382   636x      public function tick(): void
    383             {
+   384   636x          if (--$this->budget > 0) {
+   385   636x              return;
    386                 }
    387
+   388     9x          $this->pass();
    389             }
    390
    391             #[Override]
+   392   575x      public function sleep(float|int $seconds): void
    393             {
+   394   575x          $nanoseconds = Options::nanoseconds('seconds', $seconds);
+   395   570x          $strand = self::$current ?? throw new LogicException('Only a running task can sleep on the loop; call it from inside Runtime::run().');
    396
+   397   570x          if ($strand->cancelled) {
+   398     9x              throw new Cancelled();
    399                 }
    400
+   401   569x          $this->virtual?->record($seconds);
    402
+   403   569x          if ($nanoseconds === 0) {
+   404    53x              $this->pass();
    405
+   406    52x              return;
    407                 }
    408
+   409   519x          if ($strand->deadlines > 0) {
+   410    91x              $this->arm($strand);
    411                 }
    412
+   413   519x          ($this->timers ??= new Timers())->set($strand, self::after($this->now(), $nanoseconds));
+   414   519x          $this->park();
    415             }
    416
    417             #[Override]
+   418   614x      public function pass(): void
    419             {
+   420   614x          $strand = self::$current ?? throw new LogicException('Only a running task can pass; call it from inside Runtime::run().');
    421
+   422   614x          if ($strand->cancelled) {
+   423    19x              throw new Cancelled();
    424                 }
    425
+   426   600x          if ($strand->deadlines > 0) {
+   427    87x              $this->arm($strand);
    428                 }
    429
+   430   600x          $strand->state = Strand::PASSING;
+   431   600x          $this->ready[] = $strand;
+   432   600x          Fiber::suspend();
+   433   599x          $strand->state = Strand::RUNNING;
+   434   599x          $failure = $strand->failure;
    435
+   436   599x          if ($failure instanceof Throwable) {
+   437    36x              $strand->failure = null;
    438
+   439    36x              throw $failure;
    440                 }
    441             }
    442
    443             /** @param resource $stream */
+   444  2527x      public function ready(mixed $stream, bool $write, ?int $nanoseconds = null, ?Queue $or = null, bool $blocked = false): bool
    445             {
+   446  2527x          $strand = self::$current ?? throw new LogicException('Only a running task can wait for a stream; call it from inside Runtime::run().');
+   447  2527x          $driver = $this->driver ?? $this->driver();
+   448  2527x          $driver->watch($stream, $write, $strand, $blocked);
    449
+   450  2520x          if ($strand->cancelled) {
+   451     6x              $driver->unwatch($stream, $write, $strand);
    452
+   453     6x              throw new Cancelled();
    454                 }
    455
+   456  2519x          $strand->stream = $stream;
+   457  2519x          $strand->writing = $write;
    458
+   459  2519x          return $this->park($or, $nanoseconds) === true;
    460             }
    461
+   462  2128x      public function operations(): Operations
    463             {
+   464  2128x          return $this->driver()->operations();
    465             }
    466
    467             /** @param resource $stream */
+   468     5x      public function callback(mixed $stream, bool $write, Closure $callback): void
    469             {
+   470     5x          $this->driver()->watch($stream, $write, $callback);
    471             }
    472
    473             /**
    474              * @psalm-param Fiber $fiber
    475              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    476              */
    477             #[Override]
+   478     9x      public function owns(Fiber $fiber): bool
    479             {
+   480     9x          $strand = self::$current;
    481
+   482     9x          return $strand instanceof Strand && $strand->loop === $this && ($strand->fiber === $fiber || spl_object_id($fiber) === self::$dying);
    483             }
    484
+   485  3559x      private function drive(Strand $root): void
    486             {
+   487  3559x          ++self::$unstarted;
+   488  3559x          $timed = $this->logger instanceof LoggerInterface && $this->measured;
    489
+   490  3559x          for ($first = true; ; $first = false) {
+   491  3559x              if ($first) {
+   492  3559x                  $began = $timed ? hrtime(true) : 0;
+   493  3559x                  $this->step($root);
    494
+   495  3559x                  if ($timed && ($elapsed = hrtime(true) - $began) > $this->stall) {
+   496    14x                      $this->stalled($root, $elapsed);
    497                         }
    498
+   499  3559x                  if ($this->pending !== []) {
+   500    12x                      $this->report();
    501                         }
    502                     } else {
+   503  3138x                  $ready = $this->ready;
+   504  3138x                  $this->ready = [];
    505
+   506  3138x                  if (!$timed) {
+   507  3115x                      foreach ($ready as $strand) {
+   508  3114x                          $this->step($strand);
    509
+   510  3114x                          if ($this->pending !== []) {
+   511     1x                              $this->report();
    512                                 }
    513                             }
    514                         } else {
+   515    28x                      foreach ($ready as $strand) {
+   516    28x                          $began = hrtime(true);
+   517    28x                          $this->step($strand);
+   518    28x                          $elapsed = hrtime(true) - $began;
    519
+   520    28x                          if ($elapsed > $this->stall) {
+   521     4x                              $this->stalled($strand, $elapsed);
    522                                 }
    523
+   524    28x                          if ($this->pending !== []) {
+   525    14x                              $this->report();
    526                                 }
    527                             }
    528                         }
    529                     }
    530
+   531  3559x              if ($root->done) {
+   532  3555x                  $this->ready = [];
    533
+   534  3555x                  if ($this->driver instanceof Driver && $this->driver->watching() > 0) {
+   535     3x                      $this->driver = null;
    536                         }
    537
+   538  3555x                  break;
    539                     }
    540
+   541  3139x              if (Signalbox::$open > 0) {
+   542    19x                  Signalbox::dispatch();
    543                     }
    544
+   545  3139x              $due = null;
+   546  3139x              $now = 0;
+   547  3139x              $late = [];
+   548  3139x              $timers = $this->timers;
    549
+   550  3139x              if ($timers instanceof Timers && ($due = $timers->due()) !== null) {
+   551  2850x                  $now = $this->virtual instanceof VirtualClock ? $this->now() : hrtime(true);
    552
+   553  2844x                  if ($due <= $now) {
+   554  1114x                      while (($waiter = $timers->take($now)) instanceof Waiter) {
+   555  1114x                          if ($waiter instanceof Strand) {
+   556  1061x                              if ($waiter->stream === null) {
+   557   571x                                  $this->wake($waiter);
    558                                     } else {
+   559   634x                                  $late[] = $waiter;
    560                                     }
+   561    62x                          } elseif ($waiter instanceof Frame) {
+   562    62x                              $waiter->expire();
    563                                 }
    564                             }
    565
+   566  1114x                      $due = $timers->due();
    567                         }
    568                     }
    569
+   570  3138x              $bounds = $this->bounds;
    571
+   572  3138x              if ($bounds instanceof Timers && $bounds->count() > 0) {
+   573     9x                  $real = hrtime(true);
    574
+   575     9x                  while (($waiter = $bounds->take($real)) instanceof Strand) {
+   576     8x                      if ($waiter->stream === null) {
+   577     4x                          $this->wake($waiter);
    578                             } else {
+   579     4x                          $late[] = $waiter;
    580                             }
    581                         }
    582                     }
    583
+   584  3138x              if ($late !== []) {
+   585   638x                  $this->poll(0);
    586
+   587   638x                  foreach ($late as $waiter) {
+   588   638x                      $this->wake($waiter);
    589                         }
    590
+   591   638x                  continue;
    592                     }
    593
+   594  3136x              $watching = $this->driver instanceof Driver && $this->driver->watching() > 0;
    595
+   596  3136x              if ($this->ready !== []) {
+   597  2228x                  if ($watching) {
+   598  1217x                      $this->poll(0);
    599                         }
    600
+   601  2228x                  continue;
    602                     }
    603
+   604  2658x              if ($this->virtual instanceof VirtualClock) {
+   605   117x                  if (!$watching && $this->signals === 0 && $due !== null) {
+   606    94x                      $microseconds = intdiv($due - $now + 999, 1_000);
+   607    94x                      $this->virtual->advance(intdiv($microseconds, 1_000_000));
+   608    94x                      $this->virtual->advance(($microseconds % 1_000_000) / 1_000_000);
    609
+   610    94x                      continue;
    611                         }
    612
+   613    30x                  $due = $bounds?->due();
+   614    30x                  $now = hrtime(true);
    615                     }
    616
+   617  2572x              if ($due !== null) {
+   618  2505x                  $this->poll(max(0, $due - $now));
+   619   139x              } elseif ($watching || $this->signals > 0) {
+   620   123x                  $this->poll(null);
+   621    18x              } elseif ($this->deadlock instanceof Deadlock) {
+   622     5x                  throw $this->deadlock;
    623                     } else {
+   624    18x                  $this->deadlock = $this->deadlocked($root);
    625                     }
    626                 }
    627             }
    628
+   629  2978x      public static function after(int $now, int $nanoseconds): int
    630             {
+   631  2978x          return $nanoseconds < self::LATEST - $now ? $now + $nanoseconds : self::LATEST;
    632             }
    633
+   634  1055x      private function arm(Strand $strand): void
    635             {
+   636  1055x          $frames = [];
    637
+   638  1055x          for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   639  1055x              if ($frame->pending) {
+   640  1055x                  $frame->pending = false;
+   641  1055x                  $frames[] = $frame;
    642                     }
    643                 }
    644
+   645  1055x          $strand->deadlines = 0;
+   646  1055x          $timers = $this->timers ??= new Timers();
    647
+   648  1055x          for ($index = count($frames) - 1; $index >= 0; --$index) {
+   649  1055x              $timers->set($frames[$index], $frames[$index]->due);
    650                 }
    651             }
    652
+   653    18x      private function discard(Strand $root): void
    654             {
+   655    18x          $this->forget($root);
+   656    18x          $this->release($root);
+   657    18x          $this->ready = [];
+   658    18x          $this->timers = null;
+   659    18x          $this->bounds = null;
+   660    18x          $this->driver = null;
+   661    18x          $this->deadlock = null;
    662             }
    663
+   664    18x      private function deadlocked(Strand $root): Deadlock
    665             {
+   666    18x          $waiting = [];
+   667    18x          $strands = [$root];
    668
+   669    18x          while (($strand = array_pop($strands)) instanceof Strand) {
+   670    18x              if ($strand->fiber instanceof Fiber) {
+   671    18x                  $waiting[] = self::where($strand->fiber);
    672                     }
    673
+   674    18x              for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   675     7x                  for ($child = $frame->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
+   676     7x                      $strands[] = $child;
    677                         }
    678                     }
    679                 }
    680
+   681    18x          $root->cancel();
    682
+   683    18x          return new Deadlock($waiting);
    684             }
    685
    686             /**
    687              * @psalm-param Fiber $fiber
    688              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    689              */
+   690    18x      private static function where(Fiber $fiber): string
    691             {
+   692    18x          $source = dirname(__DIR__) . DIRECTORY_SEPARATOR;
+   693    18x          $innermost = null;
    694
+   695    18x          foreach (new ReflectionFiber($fiber)->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) {
+   696    18x              if (!is_array($call) || !isset($call['file'], $call['line']) || !is_string($call['file']) || !is_int($call['line'])) {
+   697     5x                  continue;
    698                     }
    699
+   700    18x              $where = $call['file'] . ':' . $call['line'];
    701
+   702    18x              if (!str_starts_with($where, $source)) {
+   703    16x                  return $where;
    704                     }
    705
+   706    18x              $innermost ??= $where;
    707                 }
    708
+   709     5x          return $innermost ?? 'an unknown place';
    710             }
    711
+   712    58x      private function release(Strand $from): void
    713             {
+   714    58x          $strands = [$from];
+   715    58x          $fibers = [];
    716
+   717    58x          while (($strand = array_pop($strands)) instanceof Strand) {
+   718    58x              $strand->halted = true;
+   719    58x              $strand->cancelled = true;
    720
+   721    58x              if ($strand->fiber instanceof Fiber) {
+   722    58x                  $fibers[spl_object_id($strand->fiber)] = $strand;
    723                     }
    724
+   725    58x              for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   726    42x                  $frame->closed = true;
+   727    42x                  $frame->cancelled = true;
    728
+   729    42x                  if ($frame->slot >= 0) {
+   730     1x                      $this->timers?->clear($frame);
    731                         }
    732
+   733    42x                  $child = $frame->firstChild;
+   734    42x                  $frame->firstChild = null;
    735
+   736    42x                  while ($child instanceof Strand) {
+   737    39x                      $next = $child->nextSibling;
+   738    39x                      $this->forget($child);
+   739    39x                      $strands[] = $child;
+   740    39x                      $child = $next;
    741                         }
    742                     }
    743                 }
    744
+   745    58x          $running = self::$current;
+   746    58x          $dying = self::$dying;
    747
    748                 try {
+   749    58x              foreach (array_reverse($fibers, true) as $id => $strand) {
+   750    58x                  self::$current = $strand;
+   751    58x                  self::$dying = $id;
+   752    58x                  $strand->fiber = null;
    753                     }
    754                 } finally {
+   755    58x              self::$current = $running;
+   756    58x              self::$dying = $dying;
    757                 }
    758             }
    759
+   760    44x      private function forget(Strand $strand): void
    761             {
+   762    44x          if ($strand->state === Strand::READY && !$strand->done && !$strand->fiber instanceof Fiber) {
+   763     5x              --self::$unstarted;
    764                 }
    765
+   766    44x          $this->detach($strand);
+   767    44x          $strand->previousSibling = null;
+   768    44x          $strand->nextSibling = null;
+   769    44x          $strand->failure = null;
+   770    44x          $strand->error ??= new Cancelled();
+   771    44x          $strand->finish();
    772             }
    773
+   774    44x      private function detach(Strand $strand): void
    775             {
+   776    44x          $strand->queue?->remove($strand);
    777
+   778    44x          if ($strand->slot >= 0) {
+   779    36x              if ($this->bounds instanceof Timers) {
+   780     1x                  $this->disarm($strand);
    781                     } else {
+   782    35x                  $this->timers?->clear($strand);
    783                     }
    784                 }
    785
+   786    44x          $stream = $strand->stream;
    787
+   788    44x          if ($stream !== null) {
+   789    10x              $strand->stream = null;
+   790    10x              $this->driver?->unwatch($stream, $strand->writing, $strand);
    791                 }
    792
+   793    44x          $strand->state = Strand::RUNNING;
    794             }
    795
+   796  3559x      private function step(Strand $strand): void
    797             {
+   798  3559x          if ($strand->done) {
+   799     3x              return;
    800                 }
    801
+   802  3559x          $previous = self::$current;
+   803  3559x          self::$current = $strand;
+   804  3559x          $this->budget = self::BUDGET;
    805
    806                 try {
+   807  3559x              $fiber = $strand->fiber;
    808
+   809  3559x              if ($fiber instanceof Fiber) {
+   810  3137x                  $fiber->resume();
    811                     } else {
+   812  3559x                  --self::$unstarted;
    813
+   814  3559x                  if (self::$spare !== []) {
+   815  3532x                      $fiber = array_pop(self::$spare);
+   816  3532x                      $strand->fiber = $fiber;
+   817  3532x                      $fiber->resume($strand);
    818                         } else {
+   819    77x                      $this->launch($strand);
    820                         }
    821                     }
    822                 } finally {
+   823  3559x              self::$current = $previous;
    824                 }
    825
+   826  3559x          if ($strand->done) {
+   827  3543x              if (self::$idle) {
+   828  3543x                  self::$idle = false;
+   829  3543x                  $fiber = $strand->fiber;
+   830  3543x                  $strand->fiber = null;
    831
+   832  3543x                  if ($fiber instanceof Fiber && count(self::$spare) < self::SPARE) {
+   833  3543x                      self::$spare[] = $fiber;
    834                         }
+   835     6x              } elseif ($strand->fiber instanceof Fiber) {
+   836     4x                  unset($fiber);
+   837     4x                  $this->detach($strand);
+   838     4x                  $this->release($strand);
    839                     }
+   840  3144x          } elseif ($strand->state === Strand::RUNNING) {
+   841    42x              unset($fiber);
+   842    42x              $work = new ReflectionFunction($strand->work);
+   843    42x              $strand->error = new ForeignSuspension((string) $work->getFileName(), (int) $work->getStartLine());
+   844    42x              $this->release($strand);
+   845    42x              $strand->end();
    846                 }
    847             }
    848
+   849   126x      private function lead(Strand $strand): void
    850             {
+   851   126x          $budget = $this->budget;
+   852   126x          $timed = $this->measured && $this->logger instanceof LoggerInterface;
+   853   126x          $began = $timed ? hrtime(true) : 0;
    854
    855                 try {
+   856   126x              $this->step($strand);
    857                 } finally {
+   858   126x              $this->budget = $budget;
    859                 }
    860
+   861   126x          if ($timed && ($elapsed = hrtime(true) - $began) > $this->stall) {
+   862     2x              $this->pending[] = [$this->logger, LogLevel::WARNING, self::STALLED, self::stall($strand, $elapsed)];
    863                 }
    864             }
    865
+   866    18x      private function stalled(Strand $strand, int $elapsed): void
    867             {
+   868    18x          $this->log(LogLevel::WARNING, self::STALLED, self::stall($strand, $elapsed));
    869             }
    870
    871             /** @return array{seconds: float, file: string, line: int} */
+   872    18x      private static function stall(Strand $strand, int $elapsed): array
    873             {
+   874    18x          $work = new ReflectionFunction($strand->work);
    875
+   876    18x          return [
+   877    18x              'seconds' => (float) $elapsed / 1e9,
+   878    18x              'file' => (string) $work->getFileName(),
+   879    18x              'line' => (int) $work->getStartLine(),
+   880    18x          ];
    881             }
    882
+   883    30x      private function report(): void
    884             {
+   885    30x          $pending = $this->pending;
+   886    30x          $this->pending = [];
    887
+   888    30x          foreach ($pending as [$logger, $level, $message, $context]) {
    889                     try {
+   890    30x                  $logger->log($level, $message, $context);
+   891     5x              } catch (Throwable) {
    892                     }
    893                 }
    894             }
    895
    896             /** @param array<string, mixed> $context */
+   897  2070x      private function log(string $level, string $message, array $context): void
    898             {
    899                 try {
+   900  2070x              $this->logger?->log($level, $message, $context);
+   901     4x          } catch (Throwable) {
    902                 }
    903             }
    904
+   905    27x      private static function admit(): void
    906             {
+   907    27x          self::$cap = self::$capacity ??= self::capacity();
+   908    27x          $fibers = self::$alive - count(self::$spare) + self::$unstarted;
    909
+   910    27x          if ($fibers >= self::$cap) {
+   911    14x              throw new FiberLimit($fibers);
    912                 }
    913             }
    914
+   915    77x      private function launch(Strand $strand): void
    916             {
+   917    77x          $fiber = new Fiber(self::$worker ??= self::worker());
+   918    77x          $strand->fiber = $fiber;
+   919    77x          ++self::$alive;
    920
    921                 try {
+   922    77x              $fiber->start($strand);
+   923     2x          } catch (Exception $exception) {
+   924     2x              --self::$alive;
+   925     2x              $strand->fiber = null;
+   926     2x              $strand->error = str_starts_with($exception->getMessage(), 'Fiber stack allocate failed') ? new FiberLimit(self::$alive + self::$unstarted) : $exception;
+   927     2x              $strand->end();
    928                 }
    929             }
    930
+   931    27x      private static function capacity(): int
    932             {
+   933    27x          $raw = @file_get_contents(self::$mappings);
+   934    27x          $raw = is_string($raw) ? trim($raw) : '';
    935
+   936    27x          if (preg_match('/^[0-9]{1,15}$/', $raw) !== 1 || (int) $raw < 1) {
+   937     6x              return PHP_INT_MAX;
    938                 }
    939
+   940    21x          return intdiv((int) $raw * 7, 16);
    941             }
    942
    943             /** @internal */
+   944    34x      public static function probe(string $mappings = self::MAPPINGS, int $threshold = self::PROBE): void
    945             {
+   946    34x          self::$mappings = $mappings;
+   947    34x          self::$capacity = null;
+   948    34x          self::$cap = $threshold;
    949             }
    950
+   951  3559x      private static function worker(): Closure
    952             {
+   953     1x          return static function (Strand $strand): void {
    954                     try {
    955                         for (;;) {
+   956  3559x                      $strand->run();
+   957  3544x                      unset($strand);
+   958  3544x                      self::$idle = true;
    959
    960                             try {
    961                                 /** @var Strand $strand */
+   962  3557x                          $strand = Fiber::suspend();
+   963    57x                      } catch (FiberError) {
+   964    10x                          self::$idle = false;
    965
+   966  3559x                          return;
    967                             }
    968                         }
    969                     } finally {
+   970    96x                  --self::$alive;
    971                     }
+   972     1x          };
    973             }
    974
+   975  3072x      private function schedule(Strand $strand): void
    976             {
+   977  3072x          $strand->queue?->remove($strand);
    978
+   979  3072x          if ($strand->slot >= 0) {
+   980  2537x              if ($this->bounds instanceof Timers) {
+   981     3x                  $this->disarm($strand);
    982                     } else {
+   983  2534x                  $this->timers?->clear($strand);
    984                     }
    985                 }
    986
+   987  3072x          $stream = $strand->stream;
    988
+   989  3072x          if ($stream !== null) {
+   990  1175x              $strand->stream = null;
+   991  1175x              $this->driver?->unwatch($stream, $strand->writing, $strand);
    992                 }
    993
+   994  3072x          $strand->state = Strand::READY;
+   995  3072x          $this->ready[] = $strand;
    996             }
    997
+   998     4x      private function disarm(Strand $strand): void
    999             {
+  1000     4x          $bounds = $this->bounds;
   1001
+  1002     4x          if ($bounds instanceof Timers && $bounds->holds($strand)) {
+  1003     3x              $bounds->clear($strand);
   1004                 } else {
+  1005     2x              $this->timers?->clear($strand);
   1006                 }
   1007             }
   1008
+  1009  2638x      private function poll(?int $timeout): void
   1010             {
+  1011  2638x          if (Signalbox::$open > 0) {
+  1012    13x              $waiters = $this->interruptible($timeout);
   1013                 } else {
+  1014  2627x              $waiters = $this->driver()->wait($timeout);
   1015                 }
   1016
+  1017  2638x          foreach ($waiters as $waiter) {
+  1018  2449x              if ($waiter instanceof Strand) {
+  1019  2445x                  $waiter->stream = null;
   1020
+  1021  2445x                  if ($waiter->state !== Strand::WAITING) {
+  1022     2x                      continue;
   1023                         }
   1024
+  1025  2443x                  if (!$waiter->queue instanceof Queue && $waiter->slot < 0) {
+  1026  1269x                      $waiter->value = true;
+  1027  1269x                      $waiter->state = Strand::READY;
+  1028  1269x                      $this->ready[] = $waiter;
   1029                         } else {
+  1030  2315x                      $this->wake($waiter, true);
   1031                         }
+  1032     7x              } elseif ($waiter instanceof Closure) {
+  1033     7x                  $waiter();
   1034                     }
   1035                 }
   1036             }
   1037
   1038             /** @return list<object> */
+  1039    13x      private function interruptible(?int $timeout): array
   1040             {
+  1041    13x          Warnings::start();
   1042
   1043                 try {
+  1044    13x              return $this->driver()->wait($timeout === null || $timeout > Signalbox::PATIENCE ? Signalbox::PATIENCE : $timeout);
   1045                 } finally {
+  1046    13x              Warnings::stop();
   1047                 }
   1048             }
   1049
+  1050  2881x      private function driver(): Driver
   1051             {
+  1052  2881x          return $this->driver ??= Drivers::make($this->backend);
   1053             }
   1054
+  1055   588x      public function now(): int
   1056             {
+  1057   588x          if (!$this->virtual instanceof VirtualClock) {
+  1058   457x              return hrtime(true);
   1059                 }
   1060
+  1061   132x          return (self::microseconds($this->virtual->now()) - $this->origin) * 1_000;
   1062             }
   1063
+  1064   165x      private static function microseconds(DateTimeInterface $time): int
   1065             {
+  1066   165x          return $time->getTimestamp() * 1_000_000 + (int) $time->format('u');
   1067             }
   1068         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
