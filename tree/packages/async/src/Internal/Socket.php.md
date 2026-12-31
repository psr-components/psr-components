[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Socket.php`

# `packages/async/src/Internal/Socket.php`

**100.0%** of lines covered: 73 of 73.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Internal/Socket.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     34             public string $owed = '';
     35
     36             public ?Strand $reading = null;
     37
     38             public ?Strand $writing = null;
     39
     40             public readonly Queue $readers;
     41
     42             public readonly Queue $writers;
     43
     44             public ?TlsInfo $tls = null;
     45
     46             public ?string $path = null;
     47
     48             public int $maker = 0;
     49
     50             public ?string $made = null;
     51
     52             /** @param resource|null $stream */
+    53  2479x      public function __construct(
     54                 public readonly Duplex $via,
     55                 public mixed $stream,
     56                 public readonly string $local,
     57                 public readonly ?string $remote,
     58                 public readonly bool $clocked = false,
     59             ) {
+    60  2479x          $this->readers = new Queue();
+    61  2479x          $this->writers = new Queue();
     62             }
     63
+    64  2464x      public function __destruct()
     65             {
+    66  2464x          $this->close();
     67             }
     68
+    69  2338x      public static function deadline(?int $nanoseconds, ?Loop $clock = null): ?int
     70             {
+    71  2338x          if ($nanoseconds === null || $nanoseconds === 0) {
+    72  1627x              return $nanoseconds;
     73                 }
     74
+    75  2165x          return Loop::after($clock instanceof Loop ? $clock->now() : hrtime(true), $nanoseconds);
     76             }
     77
+    78  2228x      public function begin(Strand $strand, bool $write, ?int $until, ?Queue $or = null): bool
     79             {
+    80  2228x          if ($this->closed) {
+    81    87x              throw new SocketClosed();
     82                 }
     83
+    84  2227x          $queue = $write ? $this->writers : $this->readers;
+    85  2227x          $holder = $write ? $this->writing : $this->reading;
+    86  2227x          $free = !$holder instanceof Strand && !$queue->head instanceof Waiter;
     87
+    88  2227x          if ($until === 0) {
+    89   895x              if (!$free) {
+    90    38x                  return false;
     91                     }
     92
+    93   861x              $this->hold($write, $strand);
     94
+    95   861x              return true;
     96                 }
     97
+    98  2178x          if ($strand->cancelled) {
+    99    21x              throw new Cancelled();
    100                 }
    101
+   102  2177x          $held = false;
    103
    104                 try {
+   105  2177x              if (!$free) {
+   106   126x                  if (!$this->await($strand, $queue, $until, $or)) {
+   107    28x                      $this->ensureOpen();
    108
+   109    27x                      return false;
    110                         }
+   111  2177x              } elseif ($write) {
+   112  2017x                  $this->writing = $strand;
    113                     } else {
+   114  2097x                  $this->reading = $strand;
    115                     }
    116
+   117  2177x              $loop = $strand->loop;
    118
+   119  2177x              if (--$loop->budget <= 0) {
+   120    63x                  $loop->pass();
    121                     }
    122
+   123  2177x              $this->ensureOpen();
    124
+   125  2177x              $held = true;
    126
+   127  2177x              return true;
    128                 } finally {
+   129  2177x              if (!$held && ($write ? $this->writing : $this->reading) === $strand) {
+   130    10x                  $this->end($write);
    131                     }
    132                 }
    133             }
    134
+   135  2226x      public function end(bool $write): void
    136             {
+   137  2226x          $queue = $write ? $this->writers : $this->readers;
    138
+   139  2226x          if (!$queue->head instanceof Waiter) {
+   140  2226x              if ($write) {
+   141  2090x                  $this->writing = null;
    142                     } else {
+   143  2153x                  $this->reading = null;
    144                     }
    145
+   146  2226x              return;
    147                 }
    148
+   149    85x          while (($turn = $queue->shift()) instanceof Turn) {
+   150    85x              $next = $turn->strand;
    151
+   152    85x              if ($next->state === Strand::WAITING) {
+   153    74x                  $this->hold($write, $next);
+   154    74x                  $next->loop->wake($next, $this);
    155
+   156    74x                  return;
    157                     }
    158                 }
    159
+   160    11x          if ($write) {
+   161     1x              $this->writing = null;
    162                 } else {
+   163    10x              $this->reading = null;
    164                 }
    165             }
    166
+   167  2473x      public function close(): void
    168             {
+   169  2473x          if ($this->closed) {
+   170  2198x              return;
    171                 }
    172
+   173  2472x          $this->closed = true;
    174
+   175  2472x          foreach ([$this->reading, $this->writing] as $strand) {
+   176  2472x              if ($strand instanceof Strand) {
+   177   881x                  $strand->loop->fail($strand, new SocketClosed());
    178                     }
    179                 }
    180
+   181  2472x          foreach ([$this->readers, $this->writers] as $queue) {
+   182  2472x              while (($turn = $queue->shift()) instanceof Turn) {
+   183    15x                  $turn->strand->loop->fail($turn->strand, new SocketClosed());
    184                     }
    185                 }
    186
+   187  2472x          $this->via->close($this);
    188             }
    189
+   190   126x      private function await(Strand $strand, Queue $queue, ?int $until, ?Queue $or): bool
    191             {
+   192   126x          $loop = $strand->loop;
    193
+   194   126x          if ($until !== null && $until <= ($this->clocked ? $loop->now() : hrtime(true))) {
+   195    10x              return false;
    196                 }
    197
+   198   116x          $turn = new Turn($strand);
+   199   116x          $queue->push($turn);
    200
    201                 try {
+   202   116x              if ($until === null) {
+   203    90x                  return $loop->park($or) === $this;
    204                     }
    205
+   206    36x              return ($this->clocked ? $loop->parkUntil($or, $until) : $loop->park($or, $until - hrtime(true))) === $this;
    207                 } finally {
+   208   116x              $queue->remove($turn);
    209                 }
    210             }
    211
+   212  2177x      private function ensureOpen(): void
    213             {
+   214  2177x          if ($this->closed) {
+   215    11x              throw new SocketClosed();
    216                 }
    217             }
    218
+   219   933x      private function hold(bool $write, ?Strand $strand): void
    220             {
+   221   933x          if ($write) {
+   222   794x              $this->writing = $strand;
    223                 } else {
+   224   407x              $this->reading = $strand;
    225                 }
    226             }
    227         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
