[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Socket.php`

# `packages/async/src/Internal/Socket.php`

**100.0%** of lines covered: 66 of 66.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Internal/Socket.php) at `c86345e`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    43   754x      public function __construct(
     44                 public readonly Duplex $via,
     45                 public mixed $stream,
     46                 public readonly string $local,
     47                 public readonly ?string $remote,
     48                 public readonly bool $clocked = false,
     49             ) {
+    50   754x          $this->readers = new Queue();
+    51   754x          $this->writers = new Queue();
     52             }
     53
+    54   755x      public function __destruct()
     55             {
+    56   755x          $this->close();
     57             }
     58
+    59   699x      public static function deadline(?int $nanoseconds, ?Loop $clock = null): ?int
     60             {
+    61   699x          if ($nanoseconds === null || $nanoseconds === 0) {
+    62   439x              return $nanoseconds;
     63                 }
     64
+    65   584x          return Loop::after($clock instanceof Loop ? $clock->now() : hrtime(true), $nanoseconds);
     66             }
     67
+    68   673x      public function begin(Strand $strand, bool $write, ?int $until, ?Queue $or = null): bool
     69             {
+    70   673x          if ($this->closed) {
+    71    42x              throw new SocketClosed();
     72                 }
     73
+    74   673x          $queue = $write ? $this->writers : $this->readers;
+    75   673x          $holder = $write ? $this->writing : $this->reading;
+    76   673x          $free = !$holder instanceof Strand && $queue->isEmpty();
     77
+    78   673x          if ($until === 0) {
+    79    80x              if (!$free) {
+    80    18x                  return false;
     81                     }
     82
+    83    66x              $this->hold($write, $strand);
     84
+    85    66x              return true;
     86                 }
     87
+    88   663x          if ($strand->cancelled) {
+    89    14x              throw new Cancelled();
     90                 }
     91
+    92   663x          $held = false;
     93
     94                 try {
+    95   663x              if (!$free) {
+    96   125x                  if (!$this->await($strand, $queue, $until, $or)) {
+    97    27x                      $this->ensureOpen();
     98
+    99    26x                      return false;
    100                         }
+   101   663x              } elseif ($write) {
+   102   563x                  $this->writing = $strand;
    103                     } else {
+   104   619x                  $this->reading = $strand;
    105                     }
    106
+   107   663x              $strand->loop->tick();
+   108   663x              $this->ensureOpen();
    109
+   110   663x              $held = true;
    111
+   112   663x              return true;
    113                 } finally {
+   114   663x              if (!$held && ($write ? $this->writing : $this->reading) === $strand) {
+   115    10x                  $this->end($write);
    116                     }
    117                 }
    118             }
    119
+   120   673x      public function end(bool $write): void
    121             {
+   122   673x          $queue = $write ? $this->writers : $this->readers;
    123
+   124   673x          while (($turn = $queue->shift()) instanceof Turn) {
+   125    84x              $next = $turn->strand;
    126
+   127    84x              if ($next->state === Strand::WAITING) {
+   128    74x                  $this->hold($write, $next);
+   129    74x                  $next->loop->wake($next, $this);
    130
+   131    74x                  return;
    132                     }
    133                 }
    134
+   135   673x          if ($write) {
+   136   577x              $this->writing = null;
    137                 } else {
+   138   633x              $this->reading = null;
    139                 }
    140             }
    141
+   142   755x      public function close(): void
    143             {
+   144   755x          if ($this->closed) {
+   145   602x              return;
    146                 }
    147
+   148   754x          $this->closed = true;
    149
+   150   754x          foreach ([$this->reading, $this->writing] as $strand) {
+   151   754x              if ($strand instanceof Strand) {
+   152   149x                  $strand->loop->fail($strand, new SocketClosed());
    153                     }
    154                 }
    155
+   156   754x          foreach ([$this->readers, $this->writers] as $queue) {
+   157   754x              while (($turn = $queue->shift()) instanceof Turn) {
+   158    15x                  $turn->strand->loop->fail($turn->strand, new SocketClosed());
    159                     }
    160                 }
    161
+   162   754x          $this->via->close($this);
    163             }
    164
+   165   125x      private function await(Strand $strand, Queue $queue, ?int $until, ?Queue $or): bool
    166             {
+   167   125x          $loop = $strand->loop;
    168
+   169   125x          if ($until !== null && $until <= ($this->clocked ? $loop->now() : hrtime(true))) {
+   170    10x              return false;
    171                 }
    172
+   173   115x          $turn = new Turn($strand);
+   174   115x          $queue->push($turn);
    175
    176                 try {
+   177   115x              if ($until === null) {
+   178    90x                  return $loop->park($or) === $this;
    179                     }
    180
+   181    35x              return ($this->clocked ? $loop->parkUntil($or, $until) : $loop->park($or, $until - hrtime(true))) === $this;
    182                 } finally {
+   183   115x              $queue->remove($turn);
    184                 }
    185             }
    186
+   187   663x      private function ensureOpen(): void
    188             {
+   189   663x          if ($this->closed) {
+   190    11x              throw new SocketClosed();
    191                 }
    192             }
    193
+   194   138x      private function hold(bool $write, ?Strand $strand): void
    195             {
+   196   138x          if ($write) {
+   197    62x              $this->writing = $strand;
    198                 } else {
+   199    94x              $this->reading = $strand;
    200                 }
    201             }
    202         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
