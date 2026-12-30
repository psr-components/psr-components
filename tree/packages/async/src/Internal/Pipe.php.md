[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Pipe.php`

# `packages/async/src/Internal/Pipe.php`

**100.0%** of lines covered: 60 of 60.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/async/src/Internal/Pipe.php) at `ffb040d`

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
      7         use Override;
      8         use PsrComponents\Async\Exceptions\ConnectionLost;
      9         use PsrComponents\Async\Exceptions\InvalidOption;
     10         use PsrComponents\Async\Exceptions\SocketClosed;
     11         use PsrComponents\Async\Net\TlsClient;
     12         use PsrComponents\Async\Net\TlsInfo;
     13         use PsrComponents\Async\Net\TlsServer;
     14
     15         /** @internal */
     16         final class Pipe implements Duplex
     17         {
     18             private string $buffer = '';
     19
     20             private bool $finished = false;
     21
     22             private bool $reset = false;
     23
     24             private ?Strand $reader = null;
     25
     26             private ?Strand $writer = null;
     27
     28             private readonly self $peer;
     29
+    30    75x      private function __construct(private readonly int $capacity, ?self $peer = null)
     31             {
+    32    75x          $this->peer = $peer ?? new self($capacity, $this);
     33             }
     34
     35             /** @return array{Socket, Socket} */
+    36    75x      public static function pair(int $buffer): array
     37             {
+    38    75x          $a = new self($buffer);
     39
+    40    75x          return [
+    41    75x              new Socket($a, null, 'loopback:a', 'loopback:b', clocked: true),
+    42    75x              new Socket($a->peer, null, 'loopback:b', 'loopback:a', clocked: true),
+    43    75x          ];
     44             }
     45
     46             #[Override]
+    47    70x      public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
     48             {
     49                 for (;;) {
+    50    70x              $buffer = $this->buffer;
     51
+    52    70x              if ($buffer !== '') {
+    53    55x                  if (strlen($buffer) <= $limit) {
+    54    55x                      $this->buffer = '';
     55                         } else {
+    56    12x                      $this->buffer = substr($buffer, $limit);
+    57    12x                      $buffer = substr($buffer, 0, $limit);
     58                         }
     59
+    60    55x                  self::wake($this->peer->writer);
     61
+    62    55x                  return $buffer;
     63                     }
     64
+    65    56x              if ($this->reset) {
+    66     1x                  $socket->lost = true;
     67
+    68     1x                  throw new ConnectionLost((string) $socket->remote);
     69                     }
     70
+    71    55x              if ($this->finished) {
+    72    18x                  $socket->ended = true;
     73
+    74    18x                  return '';
     75                     }
     76
+    77    41x              if (!$this->wait($strand, $socket, false, $until)) {
+    78    70x                  return null;
     79                     }
     80                 }
     81             }
     82
     83             #[Override]
+    84    60x      public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int
     85             {
+    86    60x          $peer = $this->peer;
     87
     88                 for (;;) {
+    89    60x              if ($this->finished || $this->reset) {
+    90     2x                  $socket->gone = true;
     91
+    92     2x                  throw new ConnectionLost((string) $socket->remote);
     93                     }
     94
+    95    60x              $room = $this->capacity - strlen($peer->buffer);
     96
+    97    60x              if ($room > 0) {
+    98    60x                  $length = strlen($bytes);
+    99    60x                  $taken = min($room, $length - $offset);
+   100    60x                  $peer->buffer .= $offset === 0 && $taken === $length ? $bytes : substr($bytes, $offset, $taken);
+   101    60x                  self::wake($peer->reader);
    102
+   103    60x                  return $taken;
    104                     }
    105
+   106    19x              if (!$this->wait($strand, $socket, true, $until)) {
+   107    60x                  return 0;
    108                     }
    109                 }
    110             }
    111
    112             #[Override]
+   113     3x      public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo
    114             {
+   115     3x          throw new InvalidOption('tls', 'cannot secure a Loopback connection, which never leaves memory; test TLS over Tcp on 127.0.0.1 instead');
    116             }
    117
    118             #[Override]
+   119    75x      public function close(Socket $socket): void
    120             {
+   121    75x          $peer = $this->peer;
    122
+   123    75x          if ($this->buffer === '') {
+   124    75x              $peer->finished = true;
    125                 } else {
+   126    10x              $peer->reset = true;
+   127    10x              $this->buffer = '';
    128                 }
    129
+   130    75x          self::wake($peer->reader);
+   131    75x          self::wake($peer->writer);
    132             }
    133
+   134    75x      private static function wake(?Strand $strand): void
    135             {
+   136    75x          if ($strand instanceof Strand) {
+   137    22x              $strand->loop->wake($strand);
    138                 }
    139             }
    140
+   141    49x      private function wait(Strand $strand, Socket $socket, bool $write, ?int $until): bool
    142             {
+   143    49x          $loop = $strand->loop;
    144
+   145    49x          if ($until === 0 || ($until !== null && $until <= $loop->now())) {
+   146    15x              return false;
    147                 }
    148
+   149    43x          if ($write) {
+   150    19x              $this->writer = $strand;
    151                 } else {
+   152    35x              $this->reader = $strand;
    153                 }
    154
    155                 try {
+   156    43x              if ($until === null) {
+   157    34x                  $loop->park();
    158                     } else {
+   159     9x                  $loop->parkUntil(null, $until);
    160                     }
    161                 } finally {
+   162    43x              if ($write) {
+   163    19x                  $this->writer = null;
    164                     } else {
+   165    35x                  $this->reader = null;
    166                     }
    167                 }
    168
+   169    31x          if ($socket->closed) {
+   170     2x              throw new SocketClosed();
    171                 }
    172
+   173    29x          return true;
    174             }
    175         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
