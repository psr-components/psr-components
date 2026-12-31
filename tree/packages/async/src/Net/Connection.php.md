[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Net](README.md) / `Connection.php`

# `packages/async/src/Net/Connection.php`

**100.0%** of lines covered: 121 of 121.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Net/Connection.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
+    28  1912x      public function __construct(private readonly Socket $socket)
     29             {
+    30  1912x          $this->local = $socket->local;
+    31  1912x          $this->remote = (string) $socket->remote;
     32             }
     33
+    34  1529x      public function read(int $limit = 65_536, float|int|null $timeout = null): ?string
     35             {
+    36  1529x          $strand = Loop::strand();
     37
+    38  1529x          if (!$strand instanceof Strand) {
+    39    61x              return Loop::outside(fn(): ?string => $this->read($limit, $timeout));
     40                 }
     41
+    42  1529x          if ($limit < 1) {
+    43    10x              throw new InvalidOption('limit', sprintf('must be at least 1, not %d', $limit));
     44                 }
     45
+    46  1519x          $socket = $this->socket;
+    47  1519x          $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null);
     48
+    49  1519x          if (!$socket->begin($strand, false, $until)) {
+    50    20x              return null;
     51                 }
     52
     53                 try {
+    54  1498x              if ($socket->lost) {
+    55     5x                  throw new ConnectionLost($this->remote);
     56                     }
     57
+    58  1498x              return $socket->ended ? '' : $socket->via->read($strand, $socket, $limit, $until);
     59                 } finally {
+    60  1498x              $socket->end(false);
     61                 }
     62             }
     63
+    64   973x      public function write(string $bytes, float|int|null $timeout = null): void
     65             {
+    66   973x          $strand = Loop::strand();
     67
+    68   973x          if (!$strand instanceof Strand) {
+    69    31x              Loop::outside(function () use ($bytes, $timeout): void {
+    70    31x                  $this->write($bytes, $timeout);
+    71    31x              });
     72
+    73    31x              return;
     74                 }
     75
+    76   973x          $socket = $this->socket;
+    77   973x          $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null);
     78
+    79   973x          if (!$socket->begin($strand, true, $until)) {
+    80    13x              throw new TimedOut((float) $timeout, 'write');
     81                 }
     82
+    83   963x          $length = strlen($bytes);
+    84   963x          $offset = 0;
     85
     86                 try {
+    87   963x              if ($socket->lost || $socket->gone) {
+    88    13x                  throw new ConnectionLost($this->remote);
     89                     }
     90
+    91   961x              if ($socket->cut) {
+    92    39x                  throw new ConnectionLost($this->remote, cut: true);
     93                     }
     94
+    95   961x              if ($socket->owed !== '' && $bytes !== '') {
+    96    75x                  self::refuseUnowed($socket, $bytes);
+    97    74x                  $owed = $socket->owed;
+    98    74x                  $handed = strlen($owed);
     99
+   100    74x                  while ($offset < $handed) {
+   101    74x                      $written = $socket->via->write($strand, $socket, $owed, $offset, $until);
    102
+   103    74x                      if ($written === 0) {
+   104     1x                          throw new TimedOut((float) $timeout, 'write');
    105                             }
    106
+   107    74x                      $offset += $written;
    108                         }
    109
+   110    74x                  $socket->owed = '';
    111                     }
    112
+   113   961x              while ($offset < $length) {
+   114   961x                  $written = $socket->via->write($strand, $socket, $bytes, $offset, $until);
    115
+   116   959x                  if ($written === 0) {
+   117    44x                      throw new TimedOut((float) $timeout, 'write');
    118                         }
    119
+   120   959x                  $offset += $written;
    121                     }
    122                 } finally {
+   123   963x              if ($offset > 0 && $offset < $length) {
+   124    70x                  $socket->cut = true;
    125                     }
    126
+   127   963x              $socket->narrowed = false;
+   128   963x              $socket->end(true);
    129                 }
    130             }
    131
+   132   733x      public function writeSome(string $bytes, float|int|null $timeout = null): int
    133             {
+   134   733x          $strand = Loop::strand();
    135
+   136   733x          if (!$strand instanceof Strand) {
+   137    17x              return Loop::outside(fn(): int => $this->writeSome($bytes, $timeout));
    138                 }
    139
+   140   733x          $socket = $this->socket;
+   141   733x          $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null);
    142
+   143   733x          if ($bytes === '' || !$socket->begin($strand, true, $until)) {
+   144    40x              return 0;
    145                 }
    146
+   147   712x          $length = strlen($bytes);
+   148   712x          $taken = 0;
+   149   712x          $handed = 0;
    150
    151                 try {
+   152   712x              if ($socket->lost || $socket->gone) {
+   153    14x                  throw new ConnectionLost($this->remote);
    154                     }
    155
+   156   712x              if ($socket->cut) {
+   157    10x                  throw new ConnectionLost($this->remote, cut: true);
    158                     }
    159
+   160   702x              $owed = $socket->owed;
    161
+   162   702x              if ($owed === '') {
+   163   702x                  $handed = min($length, Socket::CHUNK);
+   164   702x                  $taken = $socket->via->write($strand, $socket, $bytes, 0, $until);
    165                     } else {
+   166   128x                  self::refuseUnowed($socket, $bytes);
+   167   124x                  $handed = strlen($owed);
+   168   124x                  $taken = $socket->via->write($strand, $socket, $owed, 0, $until);
    169
+   170   110x                  if ($taken === $handed && $taken < $length) {
+   171    38x                      $handed += min($length - $taken, Socket::CHUNK);
    172
    173                             try {
+   174    38x                          $taken += $socket->via->write($strand, $socket, $bytes, $taken, 0);
+   175     2x                      } catch (ConnectionLost) {
+   176     2x                          $handed = $taken;
    177                             }
    178                         }
    179                     }
    180
+   181   687x              return $taken;
    182                 } finally {
+   183   712x              if ($handed > 0) {
+   184   702x                  $socket->owed = $taken < $handed ? self::owed($socket, $bytes, $taken, $handed) : '';
+   185   702x                  $socket->cut = false;
    186                     }
    187
+   188   712x              $socket->end(true);
    189                 }
    190             }
    191
+   192   313x      public function secure(TlsClient|TlsServer $tls, float|int|null $timeout = null): void
    193             {
+   194   313x          $strand = Loop::strand();
    195
+   196   313x          if (!$strand instanceof Strand) {
+   197     2x              Loop::outside(function () use ($tls, $timeout): void {
+   198     2x                  $this->secure($tls, $timeout);
+   199     2x              });
    200
+   201     1x              return;
    202                 }
    203
+   204   313x          $socket = $this->socket;
+   205   313x          $this->handshake($strand, $tls, Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null), $timeout);
    206             }
    207
    208             /** @internal */
+   209   449x      public function handshake(Strand $strand, TlsClient|TlsServer $tls, ?int $until, float|int|null $timeout): void
    210             {
+   211   449x          $socket = $this->socket;
+   212   449x          $held = 0;
+   213   449x          $info = null;
    214
    215                 try {
+   216   449x              if ($socket->begin($strand, false, $until)) {
+   217   449x                  $held = 1;
    218
+   219   449x                  if ($socket->begin($strand, true, $until)) {
+   220   449x                      $held = 2;
    221
+   222   449x                      if ($socket->tls instanceof TlsInfo) {
+   223     2x                          throw new InvalidOption('tls', 'is already in effect on this connection; secure a connection once, right after it opens or when its protocol upgrades');
    224                             }
    225
+   226   449x                      if ($socket->owed !== '') {
+   227     2x                          throw new InvalidOption('tls', sprintf('cannot start while the %d bytes the last writeSome() left uncounted on this connection are still owed; finish the short write first by offering the unwritten remainder, then secure the connection', strlen($socket->owed)));
    228                             }
    229
+   230   447x                      $socket->tls = $socket->via->handshake($strand, $socket, $tls, $until);
+   231   338x                      $info = $socket->tls;
    232                         }
    233                     }
+   234   155x          } catch (InvalidOption|MissingExtension $refused) {
+   235    19x              throw $refused;
+   236   136x          } catch (Throwable $failed) {
+   237   134x              $socket->close();
    238
+   239   134x              throw $failed;
    240                 } finally {
+   241   449x              if ($held === 2) {
+   242   449x                  $socket->end(true);
    243                     }
    244
+   245   449x              if ($held > 0) {
+   246   449x                  $socket->end(false);
    247                     }
    248                 }
    249
+   250   338x          if (!$info instanceof TlsInfo) {
+   251    26x              $socket->close();
    252
+   253    26x              throw new TimedOut((float) $timeout, 'handshake');
    254                 }
    255             }
    256
+   257  1058x      public function close(): void
    258             {
+   259  1058x          $this->socket->close();
    260             }
    261
+   262   158x      private static function owed(Socket $socket, string $bytes, int $taken, int $handed): string
    263             {
+   264   158x          if ($socket->narrowed) {
+   265     1x              $socket->narrowed = false;
+   266     1x              $handed = Socket::RECORD;
    267                 }
    268
+   269   158x          return $taken < $handed ? substr($bytes, $taken, min(Socket::RECORD, $handed - $taken)) : '';
    270             }
    271
+   272   131x      private static function refuseUnowed(Socket $socket, string $bytes): void
    273             {
+   274   131x          if (!str_starts_with($bytes, $socket->owed)) {
+   275    25x              throw new InvalidOption('bytes', sprintf('must begin with the %d bytes the last writeSome() left uncounted on this connection, since the connection may already hold part of them; offer the unwritten remainder first, then any new bytes', strlen($socket->owed)));
    276                 }
    277             }
    278         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
