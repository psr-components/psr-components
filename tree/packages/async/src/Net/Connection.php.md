[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Net](README.md) / `Connection.php`

# `packages/async/src/Net/Connection.php`

**100.0%** of lines covered: 71 of 71.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/async/src/Net/Connection.php) at `ffb040d`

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
      5         namespace PsrComponents\Async\Net;
      6
      7         use PsrComponents\Async\Exceptions\ConnectionLost;
      8         use PsrComponents\Async\Exceptions\InvalidOption;
      9         use PsrComponents\Async\Exceptions\MissingExtension;
     10         use PsrComponents\Async\Exceptions\TimedOut;
     11         use PsrComponents\Async\Internal\Loop;
     12         use PsrComponents\Async\Internal\Options;
     13         use PsrComponents\Async\Internal\Socket;
     14         use PsrComponents\Async\Internal\Strand;
     15         use Throwable;
     16
     17         final class Connection
     18         {
     19             public readonly string $local;
     20
     21             public readonly string $remote;
     22
     23             public ?TlsInfo $tls {
     24                 get => $this->socket->tls;
     25             }
     26
     27             /** @internal */
+    28   993x      public function __construct(private readonly Socket $socket)
     29             {
+    30   993x          $this->local = $socket->local;
+    31   993x          $this->remote = (string) $socket->remote;
     32             }
     33
+    34   807x      public function read(int $limit = 65_536, float|int|null $timeout = null): ?string
     35             {
+    36   807x          $strand = Loop::strand();
     37
+    38   807x          if (!$strand instanceof Strand) {
+    39    24x              return Loop::outside(fn(): ?string => $this->read($limit, $timeout));
     40                 }
     41
+    42   807x          if ($limit < 1) {
+    43    10x              throw new InvalidOption('limit', sprintf('must be at least 1, not %d', $limit));
     44                 }
     45
+    46   797x          $socket = $this->socket;
+    47   797x          $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null);
     48
+    49   797x          if (!$socket->begin($strand, false, $until)) {
+    50    20x              return null;
     51                 }
     52
     53                 try {
+    54   777x              if ($socket->lost) {
+    55     5x                  throw new ConnectionLost($this->remote);
     56                     }
     57
+    58   777x              return $socket->ended ? '' : $socket->via->read($strand, $socket, $limit, $until);
     59                 } finally {
+    60   777x              $socket->end(false);
     61                 }
     62             }
     63
+    64   781x      public function write(string $bytes, float|int|null $timeout = null): void
     65             {
+    66   781x          $strand = Loop::strand();
     67
+    68   781x          if (!$strand instanceof Strand) {
+    69    13x              Loop::outside(function () use ($bytes, $timeout): void {
+    70    13x                  $this->write($bytes, $timeout);
+    71    13x              });
     72
+    73    13x              return;
     74                 }
     75
+    76   781x          $socket = $this->socket;
+    77   781x          $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null);
     78
+    79   781x          if (!$socket->begin($strand, true, $until)) {
+    80    13x              throw new TimedOut((float) $timeout, 'write');
     81                 }
     82
+    83   771x          $length = strlen($bytes);
+    84   771x          $offset = 0;
     85
     86                 try {
+    87   771x              if ($socket->lost || $socket->gone) {
+    88    11x                  throw new ConnectionLost($this->remote);
     89                     }
     90
+    91   771x              if ($socket->cut) {
+    92    39x                  throw new ConnectionLost($this->remote, cut: true);
     93                     }
     94
+    95   771x              while ($offset < $length) {
+    96   771x                  $written = $socket->via->write($strand, $socket, $bytes, $offset, $until);
     97
+    98   769x                  if ($written === 0) {
+    99    34x                      throw new TimedOut((float) $timeout, 'write');
    100                         }
    101
+   102   769x                  $offset += $written;
    103                     }
    104                 } finally {
+   105   771x              if ($offset > 0 && $offset < $length) {
+   106    61x                  $socket->cut = true;
    107                     }
    108
+   109   771x              $socket->end(true);
    110                 }
    111             }
    112
+   113   246x      public function secure(TlsClient|TlsServer $tls, float|int|null $timeout = null): void
    114             {
+   115   246x          $strand = Loop::strand();
    116
+   117   246x          if (!$strand instanceof Strand) {
+   118     2x              Loop::outside(function () use ($tls, $timeout): void {
+   119     2x                  $this->secure($tls, $timeout);
+   120     2x              });
    121
+   122     1x              return;
    123                 }
    124
+   125   246x          $socket = $this->socket;
+   126   246x          $this->handshake($strand, $tls, Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null), $timeout);
    127             }
    128
    129             /** @internal */
+   130   252x      public function handshake(Strand $strand, TlsClient|TlsServer $tls, ?int $until, float|int|null $timeout): void
    131             {
+   132   252x          $socket = $this->socket;
+   133   252x          $held = 0;
+   134   252x          $info = null;
    135
    136                 try {
+   137   252x              if ($socket->begin($strand, false, $until)) {
+   138   252x                  $held = 1;
    139
+   140   252x                  if ($socket->begin($strand, true, $until)) {
+   141   252x                      $held = 2;
    142
+   143   252x                      if ($socket->tls instanceof TlsInfo) {
+   144     2x                          throw new InvalidOption('tls', 'is already in effect on this connection; secure a connection once, right after it opens or when its protocol upgrades');
    145                             }
    146
+   147   252x                      $socket->tls = $socket->via->handshake($strand, $socket, $tls, $until);
+   148   193x                      $info = $socket->tls;
    149                         }
    150                     }
+   151    91x          } catch (InvalidOption|MissingExtension $refused) {
+   152    17x              throw $refused;
+   153    74x          } catch (Throwable $failed) {
+   154    74x              $socket->close();
    155
+   156    74x              throw $failed;
    157                 } finally {
+   158   252x              if ($held === 2) {
+   159   252x                  $socket->end(true);
    160                     }
    161
+   162   252x              if ($held > 0) {
+   163   252x                  $socket->end(false);
    164                     }
    165                 }
    166
+   167   193x          if (!$info instanceof TlsInfo) {
+   168    18x              $socket->close();
    169
+   170    18x              throw new TimedOut((float) $timeout, 'handshake');
    171                 }
    172             }
    173
+   174   664x      public function close(): void
    175             {
+   176   664x          $this->socket->close();
    177             }
    178         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
