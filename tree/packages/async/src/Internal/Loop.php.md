[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Loop.php`

# `packages/async/src/Internal/Loop.php`

**100.0%** of lines covered: 452 of 452.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/async/src/Internal/Loop.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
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
+   102  2256x      public function __construct(
    103                 private readonly ?ClockInterface $clock,
    104                 public readonly ?LoggerInterface $logger,
    105                 public readonly int $stall,
    106                 private ?Driver $driver = null,
    107                 ?Backend $backend = null,
    108             ) {
+   109  2256x          $this->backend = $backend ?? Drivers::detect();
+   110  2256x          $this->virtual = $clock instanceof VirtualClock ? $clock : null;
+   111  2256x          $this->origin = $this->virtual instanceof VirtualClock ? self::microseconds($this->virtual->now()) : 0;
    112             }
    113
+   114  3785x      public static function strand(): ?Strand
    115             {
+   116  3785x          $strand = self::$current;
    117
+   118  3785x          if (!$strand instanceof Strand) {
+   119  1798x              return null;
    120                 }
    121
+   122  3767x          $fiber = Fiber::getCurrent();
    123
+   124  3767x          if ($strand->fiber === $fiber) {
+   125  3762x              return $strand;
    126                 }
    127
+   128    20x          return $fiber instanceof Fiber && spl_object_id($fiber) === self::$dying ? $strand : null;
    129             }
    130
    131             /**
    132              * @template T
    133              * @param Closure(): T $call
    134              * @return T
    135              */
+   136   887x      public static function outside(Closure $call): mixed
    137             {
+   138   887x          return (self::$default ??= new self(null, null, 100_000_000))->run($call);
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
+   152  3789x      public function run(Closure $main): mixed
    153             {
+   154  3789x          if ($this->driving) {
+   155     5x              $nested = new self($this->clock, $this->logger, $this->stall, backend: $this->backend);
+   156     5x              $nested->announced = true;
+   157     5x              $nested->nested = true;
    158
+   159     5x              return $nested->run($main);
    160                 }
    161
+   162  3789x          $running = self::$current;
+   163  3789x          $outer = $running instanceof Strand ? $running->loop->outer ?? $running->loop : null;
    164
+   165  3789x          if (!$this->announced) {
+   166  2250x              $this->announced = true;
+   167  2250x              $message = 'The async runtime uses the {backend} backend.';
+   168  2250x              $context = ['backend' => strtolower($this->backend->name)];
    169
+   170  2250x              if ($outer instanceof self && $this->logger instanceof LoggerInterface) {
+   171    10x                  $outer->pending[] = [$this->logger, LogLevel::DEBUG, $message, $context];
    172                     } else {
+   173  2250x                  $this->log(LogLevel::DEBUG, $message, $context);
    174                     }
    175                 }
    176
+   177  3789x          if (self::$alive + self::$unstarted >= self::$cap) {
+   178     2x              self::admit();
    179                 }
    180
+   181  3789x          $root = new Strand($this, $main);
+   182  3789x          self::$current = null;
+   183  3789x          $this->measured = !$running instanceof Strand && !$this->nested;
+   184  3789x          $this->outer = $outer;
+   185  3789x          $this->driving = true;
    186
    187                 try {
+   188  3789x              Waiting::within($this, function () use ($root): void {
    189                         try {
+   190  3789x                      $this->drive($root);
+   191    18x                  } catch (Throwable $exception) {
+   192    17x                      $this->discard($root);
    193
+   194    17x                      throw $exception;
    195                         } finally {
+   196  3789x                      if (!$root->done) {
+   197     1x                          $this->discard($root);
    198                             }
    199                         }
+   200  3789x              });
    201                 } finally {
+   202  3789x              $this->outer = null;
+   203  3789x              $this->driving = false;
+   204  3789x              self::$current = $running;
    205
+   206  3789x              if ($this->pending !== []) {
+   207     3x                  $this->report();
    208                     }
    209                 }
    210
+   211  3785x          $deadlock = $this->deadlock;
    212
+   213  3785x          if ($deadlock instanceof Deadlock) {
+   214    13x              $this->deadlock = null;
    215
+   216    13x              throw $deadlock;
    217                 }
    218
+   219  3776x          if ($root->error instanceof Throwable) {
+   220   339x              throw $root->error;
    221                 }
    222
    223                 /** @var T $result */
+   224  3563x          $result = $root->result;
    225
+   226  3563x          return $result;
    227             }
    228
+   229  2184x      public function start(Frame $home, Closure $work, bool $eager = false): Strand
    230             {
+   231  2184x          if (self::$alive + self::$unstarted >= self::$cap) {
+   232    27x              self::admit();
    233                 }
    234
+   235  2184x          ++self::$unstarted;
+   236  2184x          $strand = new Strand($this, $work, $home);
+   237  2184x          $first = $home->firstChild;
    238
+   239  2184x          if ($first instanceof Strand) {
+   240  1296x              $strand->nextSibling = $first;
+   241  1296x              $first->previousSibling = $strand;
    242                 }
    243
+   244  2184x          $home->firstChild = $strand;
+   245  2184x          ++$home->children;
+   246  2184x          $strand->halted = $home->cancelled;
+   247  2184x          $strand->cancelled = $home->cancelled;
    248
+   249  2184x          if ($eager) {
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
+   260  2094x          $this->ready[] = $strand;
    261
+   262  2094x          return $strand;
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
+   284  3093x      public function park(?Queue $queue = null, ?int $nanoseconds = null): mixed
    285             {
+   286  3093x          $strand = self::$current ?? throw new LogicException('Only a running task can park; call park() from inside Runtime::run().');
    287
+   288  3093x          if ($strand->cancelled) {
+   289     3x              throw new Cancelled();
    290                 }
    291
+   292  3093x          if ($strand->deadlines > 0) {
+   293   813x              $this->arm($strand);
    294                 }
    295
+   296  3093x          if ($nanoseconds !== null) {
+   297  2680x              $timers = $this->virtual instanceof VirtualClock ? ($this->bounds ??= new Timers()) : ($this->timers ??= new Timers());
+   298  2680x              $timers->set($strand, self::after(hrtime(true), $nanoseconds));
    299                 }
    300
+   301  3093x          $queue?->push($strand);
+   302  3093x          $strand->state = Strand::WAITING;
+   303  3093x          Fiber::suspend();
+   304  3072x          $strand->state = Strand::RUNNING;
+   305  3072x          $failure = $strand->failure;
    306
+   307  3072x          if ($failure instanceof Throwable) {
+   308  1160x              $strand->failure = null;
    309
+   310  1160x              throw $failure;
    311                 }
    312
    313                 try {
+   314  2993x              return $strand->value;
    315                 } finally {
+   316  2993x              $strand->value = null;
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
+   331  1454x      public function join(Strand $strand): void
    332             {
+   333  1454x          if ($strand->deadlines > 0) {
+   334   118x              $this->arm($strand);
    335                 }
    336
+   337  1454x          $strand->state = Strand::WAITING;
+   338  1454x          Fiber::suspend();
+   339  1453x          $strand->state = Strand::RUNNING;
    340             }
    341
+   342  3209x      public function wake(Strand $strand, mixed $value = null): void
    343             {
+   344  3209x          if ($strand->state === Strand::WAITING) {
+   345  3208x              $strand->value = $value;
+   346  3208x              $this->schedule($strand);
    347                 }
    348             }
    349
+   350   913x      public function fail(Strand $strand, Throwable $error): void
    351             {
+   352   913x          if ($strand->state === Strand::WAITING) {
+   353    93x              $strand->failure = $error;
+   354    93x              $this->schedule($strand);
    355                 }
    356             }
    357
+   358  1296x      public function interrupt(Strand $strand): void
    359             {
+   360  1296x          $state = $strand->state;
    361
+   362  1296x          if ($state === Strand::WAITING) {
+   363  1087x              $strand->failure = new Cancelled();
+   364  1087x              $this->schedule($strand);
+   365   374x          } elseif ($state === Strand::PASSING) {
+   366    37x              $strand->failure = new Cancelled();
    367                 }
    368             }
    369
+   370  1175x      public function deadline(Frame $frame, int $nanoseconds): void
    371             {
+   372  1175x          $frame->due = self::after($this->virtual instanceof VirtualClock ? $this->now() : hrtime(true), $nanoseconds);
+   373  1175x          $frame->pending = true;
+   374  1175x          ++$frame->owner->deadlines;
    375             }
    376
+   377  1112x      public function clear(Waiter $waiter): void
    378             {
+   379  1112x          $this->timers?->clear($waiter);
    380             }
    381
+   382   648x      public function tick(): void
    383             {
+   384   648x          if (--$this->budget > 0) {
+   385   648x              return;
    386                 }
    387
+   388     9x          $this->pass();
    389             }
    390
    391             #[Override]
+   392   606x      public function sleep(float|int $seconds): void
    393             {
+   394   606x          $nanoseconds = Options::nanoseconds('seconds', $seconds);
+   395   601x          $strand = self::$current ?? throw new LogicException('Only a running task can sleep on the loop; call it from inside Runtime::run().');
    396
+   397   601x          if ($strand->cancelled) {
+   398    10x              throw new Cancelled();
    399                 }
    400
+   401   600x          $this->virtual?->record($seconds);
    402
+   403   600x          if ($nanoseconds === 0) {
+   404    53x              $this->pass();
    405
+   406    52x              return;
    407                 }
    408
+   409   550x          if ($strand->deadlines > 0) {
+   410    91x              $this->arm($strand);
    411                 }
    412
+   413   550x          ($this->timers ??= new Timers())->set($strand, self::after($this->now(), $nanoseconds));
+   414   550x          $this->park();
    415             }
    416
    417             #[Override]
+   418   675x      public function pass(): void
    419             {
+   420   675x          $strand = self::$current ?? throw new LogicException('Only a running task can pass; call it from inside Runtime::run().');
    421
+   422   675x          if ($strand->cancelled) {
+   423    19x              throw new Cancelled();
    424                 }
    425
+   426   661x          if ($strand->deadlines > 0) {
+   427   133x              $this->arm($strand);
    428                 }
    429
+   430   661x          $strand->state = Strand::PASSING;
+   431   661x          $this->ready[] = $strand;
+   432   661x          Fiber::suspend();
+   433   660x          $strand->state = Strand::RUNNING;
+   434   660x          $failure = $strand->failure;
    435
+   436   660x          if ($failure instanceof Throwable) {
+   437    37x              $strand->failure = null;
    438
+   439    37x              throw $failure;
    440                 }
    441             }
    442
    443             /** @param resource $stream */
+   444  2707x      public function ready(mixed $stream, bool $write, ?int $nanoseconds = null, ?Queue $or = null, bool $blocked = false): bool
    445             {
+   446  2707x          $strand = self::$current ?? throw new LogicException('Only a running task can wait for a stream; call it from inside Runtime::run().');
+   447  2707x          $driver = $this->driver ?? $this->driver();
+   448  2707x          $driver->watch($stream, $write, $strand, $blocked);
    449
+   450  2695x          if ($strand->cancelled) {
+   451     7x              $driver->unwatch($stream, $write, $strand);
    452
+   453     7x              throw new Cancelled();
    454                 }
    455
+   456  2694x          $strand->stream = $stream;
+   457  2694x          $strand->writing = $write;
    458
+   459  2694x          return $this->park($or, $nanoseconds) === true;
    460             }
    461
+   462  2775x      public function operations(): Operations
    463             {
+   464  2775x          return $this->driver()->operations();
    465             }
    466
    467             /** @param resource $stream */
+   468   552x      public function readable(mixed $stream): ?bool
    469             {
+   470   552x          return ($this->driver ?? $this->driver())->readable($stream);
    471             }
    472
    473             /** @param resource $stream */
+   474     5x      public function callback(mixed $stream, bool $write, Closure $callback): void
    475             {
+   476     5x          $this->driver()->watch($stream, $write, $callback);
    477             }
    478
    479             /**
    480              * @psalm-param Fiber $fiber
    481              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    482              */
    483             #[Override]
+   484     9x      public function owns(Fiber $fiber): bool
    485             {
+   486     9x          $strand = self::$current;
    487
+   488     9x          return $strand instanceof Strand && $strand->loop === $this && ($strand->fiber === $fiber || spl_object_id($fiber) === self::$dying);
    489             }
    490
+   491  3789x      private function drive(Strand $root): void
    492             {
+   493  3789x          ++self::$unstarted;
+   494  3789x          $timed = $this->logger instanceof LoggerInterface && $this->measured;
    495
+   496  3789x          for ($first = true; ; $first = false) {
+   497  3789x              if ($first) {
+   498  3789x                  $began = $timed ? hrtime(true) : 0;
+   499  3789x                  $this->step($root);
    500
+   501  3789x                  if ($timed && ($elapsed = hrtime(true) - $began) > $this->stall) {
+   502    14x                      $this->stalled($root, $elapsed);
    503                         }
    504
+   505  3789x                  if ($this->pending !== []) {
+   506    12x                      $this->report();
    507                         }
    508                     } else {
+   509  3331x                  $ready = $this->ready;
+   510  3331x                  $this->ready = [];
    511
+   512  3331x                  if (!$timed) {
+   513  3308x                      foreach ($ready as $strand) {
+   514  3307x                          $this->step($strand);
    515
+   516  3307x                          if ($this->pending !== []) {
+   517     1x                              $this->report();
    518                                 }
    519                             }
    520                         } else {
+   521    28x                      foreach ($ready as $strand) {
+   522    28x                          $began = hrtime(true);
+   523    28x                          $this->step($strand);
+   524    28x                          $elapsed = hrtime(true) - $began;
    525
+   526    28x                          if ($elapsed > $this->stall) {
+   527     4x                              $this->stalled($strand, $elapsed);
    528                                 }
    529
+   530    28x                          if ($this->pending !== []) {
+   531    14x                              $this->report();
    532                                 }
    533                             }
    534                         }
    535                     }
    536
+   537  3789x              if ($root->done) {
+   538  3785x                  $this->ready = [];
    539
+   540  3785x                  if ($this->driver instanceof Driver && $this->driver->watching() > 0) {
+   541     3x                      $this->driver = null;
    542                         }
    543
+   544  3785x                  break;
    545                     }
    546
+   547  3332x              if (Signalbox::$open > 0) {
+   548    19x                  Signalbox::dispatch();
    549                     }
    550
+   551  3332x              $due = null;
+   552  3332x              $now = 0;
+   553  3332x              $late = [];
+   554  3332x              $timers = $this->timers;
    555
+   556  3332x              if ($timers instanceof Timers && ($due = $timers->due()) !== null) {
+   557  3034x                  $now = $this->virtual instanceof VirtualClock ? $this->now() : hrtime(true);
    558
+   559  3028x                  if ($due <= $now) {
+   560  1178x                      while (($waiter = $timers->take($now)) instanceof Waiter) {
+   561  1178x                          if ($waiter instanceof Strand) {
+   562  1125x                              if ($waiter->stream === null) {
+   563   610x                                  $this->wake($waiter);
    564                                     } else {
+   565   663x                                  $late[] = $waiter;
    566                                     }
+   567    62x                          } elseif ($waiter instanceof Frame) {
+   568    62x                              $waiter->expire();
    569                                 }
    570                             }
    571
+   572  1178x                      $due = $timers->due();
    573                         }
    574                     }
    575
+   576  3331x              $bounds = $this->bounds;
    577
+   578  3331x              if ($bounds instanceof Timers && $bounds->count() > 0) {
+   579     9x                  $real = hrtime(true);
    580
+   581     9x                  while (($waiter = $bounds->take($real)) instanceof Strand) {
+   582     8x                      if ($waiter->stream === null) {
+   583     4x                          $this->wake($waiter);
    584                             } else {
+   585     4x                          $late[] = $waiter;
    586                             }
    587                         }
    588                     }
    589
+   590  3331x              if ($late !== []) {
+   591   667x                  $this->poll(0);
    592
+   593   667x                  foreach ($late as $waiter) {
+   594   667x                      $this->wake($waiter);
    595                         }
    596
+   597   667x                  continue;
    598                     }
    599
+   600  3328x              $watching = $this->driver instanceof Driver && $this->driver->watching() > 0;
    601
+   602  3328x              if ($this->ready !== []) {
+   603  2341x                  if ($watching) {
+   604  1276x                      $this->poll(0);
    605                         }
    606
+   607  2341x                  continue;
    608                     }
    609
+   610  2821x              if ($this->virtual instanceof VirtualClock) {
+   611   117x                  if (!$watching && $this->signals === 0 && $due !== null) {
+   612    94x                      $microseconds = intdiv($due - $now + 999, 1_000);
+   613    94x                      $this->virtual->advance(intdiv($microseconds, 1_000_000));
+   614    94x                      $this->virtual->advance(($microseconds % 1_000_000) / 1_000_000);
    615
+   616    94x                      continue;
    617                         }
    618
+   619    30x                  $due = $bounds?->due();
+   620    30x                  $now = hrtime(true);
    621                     }
    622
+   623  2735x              if ($due !== null) {
+   624  2664x                  $this->poll(max(0, $due - $now));
+   625   143x              } elseif ($watching || $this->signals > 0) {
+   626   127x                  $this->poll(null);
+   627    18x              } elseif ($this->deadlock instanceof Deadlock) {
+   628     5x                  throw $this->deadlock;
    629                     } else {
+   630    18x                  $this->deadlock = $this->deadlocked($root);
    631                     }
    632                 }
    633             }
    634
+   635  3181x      public static function after(int $now, int $nanoseconds): int
    636             {
+   637  3181x          return $nanoseconds < self::LATEST - $now ? $now + $nanoseconds : self::LATEST;
    638             }
    639
+   640  1140x      private function arm(Strand $strand): void
    641             {
+   642  1140x          $frames = [];
    643
+   644  1140x          for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   645  1140x              if ($frame->pending) {
+   646  1140x                  $frame->pending = false;
+   647  1140x                  $frames[] = $frame;
    648                     }
    649                 }
    650
+   651  1140x          $strand->deadlines = 0;
+   652  1140x          $timers = $this->timers ??= new Timers();
    653
+   654  1140x          for ($index = count($frames) - 1; $index >= 0; --$index) {
+   655  1140x              $timers->set($frames[$index], $frames[$index]->due);
    656                 }
    657             }
    658
+   659    18x      private function discard(Strand $root): void
    660             {
+   661    18x          $this->forget($root);
+   662    18x          $this->release($root);
+   663    18x          $this->ready = [];
+   664    18x          $this->timers = null;
+   665    18x          $this->bounds = null;
+   666    18x          $this->driver = null;
+   667    18x          $this->deadlock = null;
    668             }
    669
+   670    18x      private function deadlocked(Strand $root): Deadlock
    671             {
+   672    18x          $waiting = [];
+   673    18x          $strands = [$root];
    674
+   675    18x          while (($strand = array_pop($strands)) instanceof Strand) {
+   676    18x              if ($strand->fiber instanceof Fiber) {
+   677    18x                  $waiting[] = self::where($strand->fiber);
    678                     }
    679
+   680    18x              for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   681     7x                  for ($child = $frame->firstChild; $child instanceof Strand; $child = $child->nextSibling) {
+   682     7x                      $strands[] = $child;
    683                         }
    684                     }
    685                 }
    686
+   687    18x          $root->cancel();
    688
+   689    18x          return new Deadlock($waiting);
    690             }
    691
    692             /**
    693              * @psalm-param Fiber $fiber
    694              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
    695              */
+   696    18x      private static function where(Fiber $fiber): string
    697             {
+   698    18x          $source = dirname(__DIR__) . DIRECTORY_SEPARATOR;
+   699    18x          $innermost = null;
    700
+   701    18x          foreach (new ReflectionFiber($fiber)->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) {
+   702    18x              if (!is_array($call) || !isset($call['file'], $call['line']) || !is_string($call['file']) || !is_int($call['line'])) {
+   703     5x                  continue;
    704                     }
    705
+   706    18x              $where = $call['file'] . ':' . $call['line'];
    707
+   708    18x              if (!str_starts_with($where, $source)) {
+   709    16x                  return $where;
    710                     }
    711
+   712    18x              $innermost ??= $where;
    713                 }
    714
+   715     5x          return $innermost ?? 'an unknown place';
    716             }
    717
+   718    58x      private function release(Strand $from): void
    719             {
+   720    58x          $strands = [$from];
+   721    58x          $fibers = [];
    722
+   723    58x          while (($strand = array_pop($strands)) instanceof Strand) {
+   724    58x              $strand->halted = true;
+   725    58x              $strand->cancelled = true;
    726
+   727    58x              if ($strand->fiber instanceof Fiber) {
+   728    58x                  $fibers[spl_object_id($strand->fiber)] = $strand;
    729                     }
    730
+   731    58x              for ($frame = $strand->frame; $frame instanceof Frame; $frame = $frame->outer) {
+   732    42x                  $frame->closed = true;
+   733    42x                  $frame->cancelled = true;
    734
+   735    42x                  if ($frame->slot >= 0) {
+   736     1x                      $this->timers?->clear($frame);
    737                         }
    738
+   739    42x                  $child = $frame->firstChild;
+   740    42x                  $frame->firstChild = null;
    741
+   742    42x                  while ($child instanceof Strand) {
+   743    39x                      $next = $child->nextSibling;
+   744    39x                      $this->forget($child);
+   745    39x                      $strands[] = $child;
+   746    39x                      $child = $next;
    747                         }
    748                     }
    749                 }
    750
+   751    58x          $running = self::$current;
+   752    58x          $dying = self::$dying;
    753
    754                 try {
+   755    58x              foreach (array_reverse($fibers, true) as $id => $strand) {
+   756    58x                  self::$current = $strand;
+   757    58x                  self::$dying = $id;
+   758    58x                  $strand->fiber = null;
    759                     }
    760                 } finally {
+   761    58x              self::$current = $running;
+   762    58x              self::$dying = $dying;
    763                 }
    764             }
    765
+   766    44x      private function forget(Strand $strand): void
    767             {
+   768    44x          if ($strand->state === Strand::READY && !$strand->done && !$strand->fiber instanceof Fiber) {
+   769     5x              --self::$unstarted;
    770                 }
    771
+   772    44x          $this->detach($strand);
+   773    44x          $strand->previousSibling = null;
+   774    44x          $strand->nextSibling = null;
+   775    44x          $strand->failure = null;
+   776    44x          $strand->error ??= new Cancelled();
+   777    44x          $strand->finish();
    778             }
    779
+   780    44x      private function detach(Strand $strand): void
    781             {
+   782    44x          $strand->queue?->remove($strand);
    783
+   784    44x          if ($strand->slot >= 0) {
+   785    36x              if ($this->bounds instanceof Timers) {
+   786     1x                  $this->disarm($strand);
    787                     } else {
+   788    35x                  $this->timers?->clear($strand);
    789                     }
    790                 }
    791
+   792    44x          $stream = $strand->stream;
    793
+   794    44x          if ($stream !== null) {
+   795    10x              $strand->stream = null;
+   796    10x              $this->driver?->unwatch($stream, $strand->writing, $strand);
    797                 }
    798
+   799    44x          $strand->state = Strand::RUNNING;
    800             }
    801
+   802  3789x      private function step(Strand $strand): void
    803             {
+   804  3789x          if ($strand->done) {
+   805     3x              return;
    806                 }
    807
+   808  3789x          $previous = self::$current;
+   809  3789x          self::$current = $strand;
+   810  3789x          $this->budget = self::BUDGET;
    811
    812                 try {
+   813  3789x              $fiber = $strand->fiber;
    814
+   815  3789x              if ($fiber instanceof Fiber) {
+   816  3330x                  $fiber->resume();
    817                     } else {
+   818  3789x                  --self::$unstarted;
    819
+   820  3789x                  if (self::$spare !== []) {
+   821  3762x                      $fiber = array_pop(self::$spare);
+   822  3762x                      $strand->fiber = $fiber;
+   823  3762x                      $fiber->resume($strand);
    824                         } else {
+   825    77x                      $this->launch($strand);
    826                         }
    827                     }
    828                 } finally {
+   829  3789x              self::$current = $previous;
    830                 }
    831
+   832  3789x          if ($strand->done) {
+   833  3774x              if (self::$idle) {
+   834  3774x                  self::$idle = false;
+   835  3774x                  $fiber = $strand->fiber;
+   836  3774x                  $strand->fiber = null;
    837
+   838  3774x                  if ($fiber instanceof Fiber && count(self::$spare) < self::SPARE) {
+   839  3774x                      self::$spare[] = $fiber;
    840                         }
+   841     6x              } elseif ($strand->fiber instanceof Fiber) {
+   842     4x                  unset($fiber);
+   843     4x                  $this->detach($strand);
+   844     4x                  $this->release($strand);
    845                     }
+   846  3337x          } elseif ($strand->state === Strand::RUNNING) {
+   847    42x              unset($fiber);
+   848    42x              $work = new ReflectionFunction($strand->work);
+   849    42x              $strand->error = new ForeignSuspension((string) $work->getFileName(), (int) $work->getStartLine());
+   850    42x              $this->release($strand);
+   851    42x              $strand->end();
    852                 }
    853             }
    854
+   855   126x      private function lead(Strand $strand): void
    856             {
+   857   126x          $budget = $this->budget;
+   858   126x          $timed = $this->measured && $this->logger instanceof LoggerInterface;
+   859   126x          $began = $timed ? hrtime(true) : 0;
    860
    861                 try {
+   862   126x              $this->step($strand);
    863                 } finally {
+   864   126x              $this->budget = $budget;
    865                 }
    866
+   867   126x          if ($timed && ($elapsed = hrtime(true) - $began) > $this->stall) {
+   868     2x              $this->pending[] = [$this->logger, LogLevel::WARNING, self::STALLED, self::stall($strand, $elapsed)];
    869                 }
    870             }
    871
+   872    18x      private function stalled(Strand $strand, int $elapsed): void
    873             {
+   874    18x          $this->log(LogLevel::WARNING, self::STALLED, self::stall($strand, $elapsed));
    875             }
    876
    877             /** @return array{seconds: float, file: string, line: int} */
+   878    18x      private static function stall(Strand $strand, int $elapsed): array
    879             {
+   880    18x          $work = new ReflectionFunction($strand->work);
    881
+   882    18x          return [
+   883    18x              'seconds' => (float) $elapsed / 1e9,
+   884    18x              'file' => (string) $work->getFileName(),
+   885    18x              'line' => (int) $work->getStartLine(),
+   886    18x          ];
    887             }
    888
+   889    30x      private function report(): void
    890             {
+   891    30x          $pending = $this->pending;
+   892    30x          $this->pending = [];
    893
+   894    30x          foreach ($pending as [$logger, $level, $message, $context]) {
    895                     try {
+   896    30x                  $logger->log($level, $message, $context);
+   897     5x              } catch (Throwable) {
    898                     }
    899                 }
    900             }
    901
    902             /** @param array<string, mixed> $context */
+   903  2251x      private function log(string $level, string $message, array $context): void
    904             {
    905                 try {
+   906  2251x              $this->logger?->log($level, $message, $context);
+   907     4x          } catch (Throwable) {
    908                 }
    909             }
    910
+   911    27x      private static function admit(): void
    912             {
+   913    27x          self::$cap = self::$capacity ??= self::capacity();
+   914    27x          $fibers = self::$alive - count(self::$spare) + self::$unstarted;
    915
+   916    27x          if ($fibers >= self::$cap) {
+   917    14x              throw new FiberLimit($fibers);
    918                 }
    919             }
    920
+   921    77x      private function launch(Strand $strand): void
    922             {
+   923    77x          $fiber = new Fiber(self::$worker ??= self::worker());
+   924    77x          $strand->fiber = $fiber;
+   925    77x          ++self::$alive;
    926
    927                 try {
+   928    77x              $fiber->start($strand);
+   929     2x          } catch (Exception $exception) {
+   930     2x              --self::$alive;
+   931     2x              $strand->fiber = null;
+   932     2x              $strand->error = str_starts_with($exception->getMessage(), 'Fiber stack allocate failed') ? new FiberLimit(self::$alive + self::$unstarted) : $exception;
+   933     2x              $strand->end();
    934                 }
    935             }
    936
+   937    27x      private static function capacity(): int
    938             {
+   939    27x          $raw = @file_get_contents(self::$mappings);
+   940    27x          $raw = is_string($raw) ? trim($raw) : '';
    941
+   942    27x          if (preg_match('/^[0-9]{1,15}$/', $raw) !== 1 || (int) $raw < 1) {
+   943     6x              return PHP_INT_MAX;
    944                 }
    945
+   946    21x          return intdiv((int) $raw * 7, 16);
    947             }
    948
    949             /** @internal */
+   950    34x      public static function probe(string $mappings = self::MAPPINGS, int $threshold = self::PROBE): void
    951             {
+   952    34x          self::$mappings = $mappings;
+   953    34x          self::$capacity = null;
+   954    34x          self::$cap = $threshold;
    955             }
    956
+   957  3789x      private static function worker(): Closure
    958             {
+   959     1x          return static function (Strand $strand): void {
    960                     try {
    961                         for (;;) {
+   962  3789x                      $strand->run();
+   963  3775x                      unset($strand);
+   964  3775x                      self::$idle = true;
    965
    966                             try {
    967                                 /** @var Strand $strand */
+   968  3787x                          $strand = Fiber::suspend();
+   969    57x                      } catch (FiberError) {
+   970    10x                          self::$idle = false;
    971
+   972  3789x                          return;
    973                             }
    974                         }
    975                     } finally {
+   976    96x                  --self::$alive;
    977                     }
+   978     1x          };
    979             }
    980
+   981  3250x      private function schedule(Strand $strand): void
    982             {
+   983  3250x          $strand->queue?->remove($strand);
    984
+   985  3250x          if ($strand->slot >= 0) {
+   986  2686x              if ($this->bounds instanceof Timers) {
+   987     3x                  $this->disarm($strand);
    988                     } else {
+   989  2683x                  $this->timers?->clear($strand);
    990                     }
    991                 }
    992
+   993  3250x          $stream = $strand->stream;
    994
+   995  3250x          if ($stream !== null) {
+   996  1257x              $strand->stream = null;
+   997  1257x              $this->driver?->unwatch($stream, $strand->writing, $strand);
    998                 }
    999
+  1000  3250x          $strand->state = Strand::READY;
+  1001  3250x          $this->ready[] = $strand;
   1002             }
   1003
+  1004     4x      private function disarm(Strand $strand): void
   1005             {
+  1006     4x          $bounds = $this->bounds;
   1007
+  1008     4x          if ($bounds instanceof Timers && $bounds->holds($strand)) {
+  1009     3x              $bounds->clear($strand);
   1010                 } else {
+  1011     2x              $this->timers?->clear($strand);
   1012                 }
   1013             }
   1014
+  1015  2804x      private function poll(?int $timeout): void
   1016             {
+  1017  2804x          if (Signalbox::$open > 0) {
+  1018    13x              $waiters = $this->interruptible($timeout);
   1019                 } else {
+  1020  2793x              $waiters = $this->driver()->wait($timeout);
   1021                 }
   1022
+  1023  2804x          foreach ($waiters as $waiter) {
+  1024  2589x              if ($waiter instanceof Strand) {
+  1025  2585x                  $waiter->stream = null;
   1026
+  1027  2585x                  if ($waiter->state !== Strand::WAITING) {
+  1028     2x                      continue;
   1029                         }
   1030
+  1031  2583x                  if (!$waiter->queue instanceof Queue && $waiter->slot < 0) {
+  1032  1291x                      $waiter->value = true;
+  1033  1291x                      $waiter->state = Strand::READY;
+  1034  1291x                      $this->ready[] = $waiter;
   1035                         } else {
+  1036  2443x                      $this->wake($waiter, true);
   1037                         }
+  1038     7x              } elseif ($waiter instanceof Closure) {
+  1039     7x                  $waiter();
   1040                     }
   1041                 }
   1042             }
   1043
   1044             /** @return list<object> */
+  1045    13x      private function interruptible(?int $timeout): array
   1046             {
+  1047    13x          Warnings::start();
   1048
   1049                 try {
+  1050    13x              return $this->driver()->wait($timeout === null || $timeout > Signalbox::PATIENCE ? Signalbox::PATIENCE : $timeout);
   1051                 } finally {
+  1052    13x              Warnings::stop();
   1053                 }
   1054             }
   1055
+  1056  3123x      private function driver(): Driver
   1057             {
+  1058  3123x          return $this->driver ??= Drivers::make($this->backend);
   1059             }
   1060
+  1061   619x      public function now(): int
   1062             {
+  1063   619x          if (!$this->virtual instanceof VirtualClock) {
+  1064   488x              return hrtime(true);
   1065                 }
   1066
+  1067   132x          return (self::microseconds($this->virtual->now()) - $this->origin) * 1_000;
   1068             }
   1069
+  1070   165x      private static function microseconds(DateTimeInterface $time): int
   1071             {
+  1072   165x          return $time->getTimestamp() * 1_000_000 + (int) $time->format('u');
   1073             }
   1074         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
