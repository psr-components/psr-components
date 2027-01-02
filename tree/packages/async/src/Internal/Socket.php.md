[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Socket.php`

# `packages/async/src/Internal/Socket.php`

**100.0%** of lines covered: 79 of 79.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/async/src/Internal/Socket.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
| 2026-12-30 | no change | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |
| 2026-12-29 | added | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Internal;
      6
      7         use PsrComponents\Async\Exceptions\Cancelled;
      8         use PsrComponents\Async\Exceptions\SocketClosed;
      9         use PsrComponents\Async\Net\TlsInfo;
     10
     11         /** @internal */
     12         final class Socket
     13         {
     14             public const int CHUNK = 262_144;
     15
     16             public const int RECORD = 16_384;
     17
     18             public bool $closed = false;
     19
     20             public bool $ended = false;
     21
     22             public bool $lost = false;
     23
     24             public bool $gone = false;
     25
     26             public bool $cut = false;
     27
     28             public bool $narrowed = false;
     29
     30             public int $waitsFirst = 0;
     31
     32             public int $backoff = 0;
     33
     34             public int $reports = 0;
     35
     36             public string $owed = '';
     37
     38             public ?Strand $reading = null;
     39
     40             public ?Strand $writing = null;
     41
     42             public readonly Queue $readers;
     43
     44             public readonly Queue $writers;
     45
     46             public ?TlsInfo $tls = null;
     47
     48             public ?string $path = null;
     49
     50             public int $maker = 0;
     51
     52             public ?string $made = null;
     53
     54             public \Socket|false|null $imported = null;
     55
     56             public bool $received = false;
     57
     58             /** @param resource|null $stream */
+    59  3122x      public function __construct(
     60                 public readonly Duplex $via,
     61                 public mixed $stream,
     62                 public readonly string $local,
     63                 public readonly ?string $remote,
     64                 public readonly bool $clocked = false,
     65             ) {
+    66  3122x          $this->readers = new Queue();
+    67  3122x          $this->writers = new Queue();
     68             }
     69
+    70  3105x      public function __destruct()
     71             {
+    72  3105x          $this->close();
     73             }
     74
+    75  2939x      public static function deadline(?int $nanoseconds, ?Loop $clock = null): ?int
     76             {
+    77  2939x          if ($nanoseconds === null || $nanoseconds === 0) {
+    78  1618x              return $nanoseconds;
     79                 }
     80
+    81  2770x          return Loop::after($clock instanceof Loop ? $clock->now() : hrtime(true), $nanoseconds);
     82             }
     83
+    84  2874x      public function free(bool $write): bool
     85             {
+    86  2874x          if ($this->closed) {
+    87    95x              throw new SocketClosed();
     88                 }
     89
+    90  2873x          return $write
+    91  2698x              ? !$this->writing instanceof Strand && !$this->writers->head instanceof Waiter
+    92  2873x              : !$this->reading instanceof Strand && !$this->readers->head instanceof Waiter;
     93             }
     94
+    95  2835x      public function begin(Strand $strand, bool $write, ?int $until, ?Queue $or = null): bool
     96             {
+    97  2835x          $free = $this->free($write);
     98
+    99  2834x          if ($until === 0) {
+   100   876x              if (!$free) {
+   101    38x                  return false;
    102                     }
    103
+   104   838x              if ($write) {
+   105   748x                  $this->writing = $strand;
    106                     } else {
+   107   356x                  $this->reading = $strand;
    108                     }
    109
+   110   838x              return true;
    111                 }
    112
+   113  2785x          if ($strand->cancelled) {
+   114    21x              throw new Cancelled();
    115                 }
    116
+   117  2784x          $loop = $strand->loop;
    118
+   119  2784x          if ($free) {
+   120  2784x              if ($write) {
+   121  2171x                  $this->writing = $strand;
    122                     } else {
+   123  2680x                  $this->reading = $strand;
    124                     }
    125
+   126  2784x              if (--$loop->budget > 0) {
+   127  2784x                  return true;
    128                     }
    129                 }
    130
+   131   187x          $held = false;
    132
    133                 try {
+   134   187x              if (!$free) {
+   135   132x                  if (!$this->await($strand, $write ? $this->writers : $this->readers, $until, $or)) {
+   136    34x                      $this->ensureOpen();
    137
+   138    33x                      return false;
    139                         }
    140
+   141    74x                  --$loop->budget;
    142                     } else {
+   143    67x                  $loop->pass();
    144                     }
    145
+   146   133x              $this->ensureOpen();
    147
+   148   123x              $held = true;
    149
+   150   123x              return true;
    151                 } finally {
+   152   187x              if (!$held && ($write ? $this->writing : $this->reading) === $strand) {
+   153    10x                  $this->end($write);
    154                     }
    155                 }
    156             }
    157
+   158  2833x      public function end(bool $write): void
    159             {
+   160  2833x          $queue = $write ? $this->writers : $this->readers;
    161
+   162  2833x          if (!$queue->head instanceof Waiter) {
+   163  2833x              if ($write) {
+   164  2244x                  $this->writing = null;
    165                     } else {
+   166  2736x                  $this->reading = null;
    167                     }
    168
+   169  2833x              return;
    170                 }
    171
+   172    85x          while (($turn = $queue->shift()) instanceof Turn) {
+   173    85x              $next = $turn->strand;
    174
+   175    85x              if ($next->state === Strand::WAITING) {
+   176    74x                  $this->hold($write, $next);
+   177    74x                  $next->loop->wake($next, $this);
    178
+   179    74x                  return;
    180                     }
    181                 }
    182
+   183    11x          if ($write) {
+   184     1x              $this->writing = null;
    185                 } else {
+   186    10x              $this->reading = null;
    187                 }
    188             }
    189
+   190  3114x      public function close(): void
    191             {
+   192  3114x          if ($this->closed) {
+   193  2839x              return;
    194                 }
    195
+   196  3114x          $this->closed = true;
    197
+   198  3114x          foreach ([$this->reading, $this->writing] as $strand) {
+   199  3114x              if ($strand instanceof Strand) {
+   200   910x                  $strand->loop->fail($strand, new SocketClosed());
    201                     }
    202                 }
    203
+   204  3114x          foreach ([$this->readers, $this->writers] as $queue) {
+   205  3114x              while (($turn = $queue->shift()) instanceof Turn) {
+   206    15x                  $turn->strand->loop->fail($turn->strand, new SocketClosed());
    207                     }
    208                 }
    209
+   210  3114x          $this->via->close($this);
    211             }
    212
+   213   132x      private function await(Strand $strand, Queue $queue, ?int $until, ?Queue $or): bool
    214             {
+   215   132x          $loop = $strand->loop;
    216
+   217   132x          if ($until !== null && $until <= ($this->clocked ? $loop->now() : hrtime(true))) {
+   218    10x              return false;
    219                 }
    220
+   221   122x          $turn = new Turn($strand);
+   222   122x          $queue->push($turn);
    223
    224                 try {
+   225   122x              if ($until === null) {
+   226    90x                  return $loop->park($or) === $this;
    227                     }
    228
+   229    42x              return ($this->clocked ? $loop->parkUntil($or, $until) : $loop->park($or, $until - hrtime(true))) === $this;
    230                 } finally {
+   231   122x              $queue->remove($turn);
    232                 }
    233             }
    234
+   235   155x      private function ensureOpen(): void
    236             {
+   237   155x          if ($this->closed) {
+   238    11x              throw new SocketClosed();
    239                 }
    240             }
    241
+   242    74x      private function hold(bool $write, ?Strand $strand): void
    243             {
+   244    74x          if ($write) {
+   245    32x              $this->writing = $strand;
    246                 } else {
+   247    42x              $this->reading = $strand;
    248                 }
    249             }
    250         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
