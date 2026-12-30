[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Socket.php`

# `packages/async/src/Internal/Socket.php`

**100.0%** of lines covered: 73 of 73.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/async/src/Internal/Socket.php) at `ffb040d`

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
     14             public bool $closed = false;
     15
     16             public bool $ended = false;
     17
     18             public bool $lost = false;
     19
     20             public bool $gone = false;
     21
     22             public bool $cut = false;
     23
     24             public bool $drained = false;
     25
     26             public ?Strand $reading = null;
     27
     28             public ?Strand $writing = null;
     29
     30             public readonly Queue $readers;
     31
     32             public readonly Queue $writers;
     33
     34             public ?TlsInfo $tls = null;
     35
     36             public ?string $path = null;
     37
     38             public int $maker = 0;
     39
     40             public ?string $made = null;
     41
     42             /** @param resource|null $stream */
+    43  1512x      public function __construct(
     44                 public readonly Duplex $via,
     45                 public mixed $stream,
     46                 public readonly string $local,
     47                 public readonly ?string $remote,
     48                 public readonly bool $clocked = false,
     49             ) {
+    50  1512x          $this->readers = new Queue();
+    51  1512x          $this->writers = new Queue();
     52             }
     53
+    54  1513x      public function __destruct()
     55             {
+    56  1513x          $this->close();
     57             }
     58
+    59  1354x      public static function deadline(?int $nanoseconds, ?Loop $clock = null): ?int
     60             {
+    61  1354x          if ($nanoseconds === null || $nanoseconds === 0) {
+    62  1076x              return $nanoseconds;
     63                 }
     64
+    65  1229x          return Loop::after($clock instanceof Loop ? $clock->now() : hrtime(true), $nanoseconds);
     66             }
     67
+    68  1314x      public function begin(Strand $strand, bool $write, ?int $until, ?Queue $or = null): bool
     69             {
+    70  1314x          if ($this->closed) {
+    71    64x              throw new SocketClosed();
     72                 }
     73
+    74  1314x          $queue = $write ? $this->writers : $this->readers;
+    75  1314x          $holder = $write ? $this->writing : $this->reading;
+    76  1314x          $free = !$holder instanceof Strand && !$queue->head instanceof Waiter;
     77
+    78  1314x          if ($until === 0) {
+    79   406x              if (!$free) {
+    80    18x                  return false;
     81                     }
     82
+    83   392x              $this->hold($write, $strand);
     84
+    85   392x              return true;
     86                 }
     87
+    88  1304x          if ($strand->cancelled) {
+    89    14x              throw new Cancelled();
     90                 }
     91
+    92  1304x          $held = false;
     93
     94                 try {
+    95  1304x              if (!$free) {
+    96   126x                  if (!$this->await($strand, $queue, $until, $or)) {
+    97    28x                      $this->ensureOpen();
     98
+    99    27x                      return false;
    100                         }
+   101  1304x              } elseif ($write) {
+   102  1167x                  $this->writing = $strand;
    103                     } else {
+   104  1259x                  $this->reading = $strand;
    105                     }
    106
+   107  1304x              $loop = $strand->loop;
    108
+   109  1304x              if (--$loop->budget <= 0) {
+   110    36x                  $loop->pass();
    111                     }
    112
+   113  1304x              $this->ensureOpen();
    114
+   115  1304x              $held = true;
    116
+   117  1304x              return true;
    118                 } finally {
+   119  1304x              if (!$held && ($write ? $this->writing : $this->reading) === $strand) {
+   120    10x                  $this->end($write);
    121                     }
    122                 }
    123             }
    124
+   125  1314x      public function end(bool $write): void
    126             {
+   127  1314x          $queue = $write ? $this->writers : $this->readers;
    128
+   129  1314x          if (!$queue->head instanceof Waiter) {
+   130  1314x              if ($write) {
+   131  1212x                  $this->writing = null;
    132                     } else {
+   133  1274x                  $this->reading = null;
    134                     }
    135
+   136  1314x              return;
    137                 }
    138
+   139    85x          while (($turn = $queue->shift()) instanceof Turn) {
+   140    85x              $next = $turn->strand;
    141
+   142    85x              if ($next->state === Strand::WAITING) {
+   143    74x                  $this->hold($write, $next);
+   144    74x                  $next->loop->wake($next, $this);
    145
+   146    74x                  return;
    147                     }
    148                 }
    149
+   150    11x          if ($write) {
+   151     1x              $this->writing = null;
    152                 } else {
+   153    10x              $this->reading = null;
    154                 }
    155             }
    156
+   157  1513x      public function close(): void
    158             {
+   159  1513x          if ($this->closed) {
+   160  1355x              return;
    161                 }
    162
+   163  1512x          $this->closed = true;
    164
+   165  1512x          foreach ([$this->reading, $this->writing] as $strand) {
+   166  1512x              if ($strand instanceof Strand) {
+   167   777x                  $strand->loop->fail($strand, new SocketClosed());
    168                     }
    169                 }
    170
+   171  1512x          foreach ([$this->readers, $this->writers] as $queue) {
+   172  1512x              while (($turn = $queue->shift()) instanceof Turn) {
+   173    15x                  $turn->strand->loop->fail($turn->strand, new SocketClosed());
    174                     }
    175                 }
    176
+   177  1512x          $this->via->close($this);
    178             }
    179
+   180   126x      private function await(Strand $strand, Queue $queue, ?int $until, ?Queue $or): bool
    181             {
+   182   126x          $loop = $strand->loop;
    183
+   184   126x          if ($until !== null && $until <= ($this->clocked ? $loop->now() : hrtime(true))) {
+   185    10x              return false;
    186                 }
    187
+   188   116x          $turn = new Turn($strand);
+   189   116x          $queue->push($turn);
    190
    191                 try {
+   192   116x              if ($until === null) {
+   193    90x                  return $loop->park($or) === $this;
    194                     }
    195
+   196    36x              return ($this->clocked ? $loop->parkUntil($or, $until) : $loop->park($or, $until - hrtime(true))) === $this;
    197                 } finally {
+   198   116x              $queue->remove($turn);
    199                 }
    200             }
    201
+   202  1304x      private function ensureOpen(): void
    203             {
+   204  1304x          if ($this->closed) {
+   205    11x              throw new SocketClosed();
    206                 }
    207             }
    208
+   209   464x      private function hold(bool $write, ?Strand $strand): void
    210             {
+   211   464x          if ($write) {
+   212   388x              $this->writing = $strand;
    213                 } else {
+   214    95x              $this->reading = $strand;
    215                 }
    216             }
    217         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
