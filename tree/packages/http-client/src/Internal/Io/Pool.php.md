[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Pool.php`

# `packages/http-client/src/Internal/Io/Pool.php`

**100.0%** of lines covered: 186 of 186.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Internal/Io/Pool.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Io;
      6
      7         use PsrComponents\Async\Condition;
      8         use PsrComponents\Http\Client\Http2;
      9         use PsrComponents\Http\Client\Http3;
     10         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     11         use PsrComponents\Http\Client\Internal\Http2\Session;
     12         use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
     13         use PsrComponents\Http\Client\Internal\Http3\Session as Http3Session;
     14         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     15         use PsrComponents\Http\Client\NetworkFailure;
     16         use Throwable;
     17
     18         /**
     19          * @internal
     20          */
     21         final class Pool
     22         {
     23             private const int TOTAL = 64;
     24
     25             private const float POLL = 0.05;
     26
     27             /** @var list<Connection> */
     28             private array $idle = [];
     29
     30             /** @var array<string, array<int, Connection>> */
     31             private array $shared = [];
     32
     33             /** @var array<int, int> */
     34             private array $streams = [];
     35
     36             /** @var array<string, int> */
     37             private array $open = [];
     38
     39             /** @var array<string, bool> */
     40             private array $sharing = [];
     41
     42             /** @var array<string, true> */
     43             private array $pending = [];
     44
     45             /** @var array<string, array<int, array{Condition, bool, ?Connection}>> */
     46             private array $waiting = [];
     47
     48             /** @var array<int, Connection|Failure|true> */
     49             private array $handed = [];
     50
     51             /** @param list<string> $credentials */
+    52   712x      public function __construct(private readonly float $idleSeconds = 30, private readonly int $perOrigin = 8, private readonly Http2 $http2 = Http2::Off, private readonly array $credentials = [], private readonly Http3 $http3 = Http3::Off) {}
     53
+    54   670x      public function acquire(string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
     55             {
+    56   670x          if (!$fresh) {
+    57   670x              $available = $this->stream($origin, $avoid) ?? $this->take($origin);
     58
+    59   670x              if ($available instanceof Connection) {
+    60    83x                  return $available;
     61                     }
+    62    25x          } elseif (($this->open[$origin] ?? 0) >= $this->perOrigin) {
+    63     7x              $this->spare($origin);
     64                 }
     65
+    66   670x          if (($fresh || !isset($this->pending[$origin])) && ($this->open[$origin] ?? 0) < $this->perOrigin) {
+    67   670x              $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
     68
+    69   670x              if (!$fresh && ($this->sharing[$origin] ?? true) && $this->mayShare($origin)) {
+    70   402x                  $this->pending[$origin] = true;
     71                     }
     72
+    73   670x              return null;
     74                 }
     75
+    76    44x          return $this->wait($origin, $deadline, $fresh, $avoid);
     77             }
     78
+    79   632x      public function opened(Connection $connection): void
     80             {
+    81   632x          $session = $connection->shared() ? $this->sessionFor($connection) : null;
+    82   631x          $origin = $connection->origin;
+    83   631x          unset($this->pending[$origin]);
+    84   631x          $this->sharing[$origin] = $connection->shared();
     85
+    86   631x          if (!$session instanceof Multiplexed) {
+    87   261x              while (($this->open[$origin] ?? 0) < $this->perOrigin && $this->hand($origin, true)) {
+    88     1x                  $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
     89                     }
     90
+    91   261x              return;
     92                 }
     93
+    94   373x          $this->shared[$origin][spl_object_id($connection)] = $connection;
+    95   373x          $this->streams[spl_object_id($connection)] = 1;
+    96   373x          $session->alive();
+    97   373x          $this->share($connection);
     98             }
     99
+   100    32x      public function failed(string $origin, ?Failure $failure = null): void
    101             {
+   102    32x          if (isset($this->pending[$origin]) && $failure instanceof Failure) {
+   103    21x              foreach ($this->waiting[$origin] ?? [] as $id => $waiter) {
+   104     2x                  $this->handed[$id] = $failure;
+   105     2x                  $waiter[0]->wake();
    106                     }
    107
+   108    21x              unset($this->waiting[$origin]);
    109                 }
    110
+   111    32x          unset($this->pending[$origin]);
+   112    32x          $this->vacate($origin);
    113             }
    114
+   115   367x      public function finished(Connection $connection): void
    116             {
+   117   367x          $id = spl_object_id($connection);
+   118   367x          $this->streams[$id] = max(0, ($this->streams[$id] ?? 1) - 1);
+   119   367x          $usable = $this->session($connection) instanceof Multiplexed;
    120
+   121   367x          if ($usable && $this->streams[$id] === 0) {
+   122   341x              $connection->idle();
    123                 }
    124
+   125   367x          $this->share($connection);
    126
+   127   367x          if ($this->streams[$id] > 0 || ($usable && !array_any($this->waiting[$connection->origin] ?? [], static fn(array $waiter): bool => $waiter[1]))) {
+   128   340x              $this->trim();
    129
+   130   340x              return;
    131                 }
    132
+   133    54x          $this->discard($connection);
    134             }
    135
+   136   679x      public function take(string $origin): ?Connection
    137             {
+   138   679x          $this->sweep();
    139
+   140   679x          for ($i = count($this->idle) - 1; $i >= 0; --$i) {
+   141    47x              $connection = $this->idle[$i];
    142
+   143    47x              if ($connection->origin !== $origin) {
+   144    10x                  continue;
    145                     }
    146
+   147    41x              array_splice($this->idle, $i, 1);
    148
+   149    41x              if ($connection->alive()) {
+   150    38x                  return $connection;
    151                     }
    152
+   153     3x              $this->discard($connection);
    154                 }
    155
+   156   677x          return null;
    157             }
    158
+   159   229x      public function release(Connection $connection): void
    160             {
+   161   229x          if (!$connection->reusable) {
+   162    49x              $this->discard($connection);
    163
+   164    49x              return;
    165                 }
    166
+   167   189x          $connection->idle();
    168
+   169   189x          if ($this->hand($connection->origin, $connection)) {
+   170     8x              return;
    171                 }
    172
+   173   187x          $this->sweep();
+   174   187x          $sameOrigin = array_keys(array_filter($this->idle, static fn(Connection $idle): bool => $idle->origin === $connection->origin));
    175
+   176   187x          if (count($sameOrigin) >= $this->perOrigin) {
+   177     1x              $this->evict($sameOrigin[0]);
    178                 }
    179
+   180   187x          $this->idle[] = $connection;
+   181   187x          $this->trim();
    182             }
    183
+   184   197x      public function discard(Connection $connection): void
    185             {
+   186   197x          $id = spl_object_id($connection);
+   187   197x          $held = !$connection->shared() || isset($this->shared[$connection->origin][$id]);
+   188   197x          unset($this->shared[$connection->origin][$id], $this->streams[$id]);
    189
+   190   197x          if (($this->shared[$connection->origin] ?? null) === []) {
+   191    65x              unset($this->shared[$connection->origin]);
    192                 }
    193
+   194   197x          $connection->close();
    195
+   196   197x          if ($held) {
+   197   197x              $this->vacate($connection->origin);
    198                 }
    199             }
    200
+   201   232x      public function vacate(string $origin): void
    202             {
+   203   232x          if (!isset($this->pending[$origin]) && $this->hand($origin, true)) {
+   204     8x              return;
    205                 }
    206
+   207   225x          $open = ($this->open[$origin] ?? 0) - 1;
    208
+   209   225x          if ($open > 0) {
+   210    12x              $this->open[$origin] = $open;
    211                 } else {
+   212   217x              unset($this->open[$origin]);
    213                 }
    214             }
    215
+   216     7x      private function spare(string $origin): void
    217             {
+   218     7x          foreach ($this->shared[$origin] ?? [] as $id => $connection) {
+   219     2x              if ($this->streams[$id] === 0) {
+   220     1x                  $this->discard($connection);
    221
+   222     1x                  return;
    223                     }
    224                 }
    225
+   226     6x          foreach ($this->idle as $index => $connection) {
+   227     1x              if ($connection->origin === $origin) {
+   228     1x                  $this->evict($index);
    229
+   230     1x                  return;
    231                     }
    232                 }
    233             }
    234
+   235   374x      private function sessionFor(Connection $connection): Multiplexed
    236             {
    237                 try {
+   238   374x              return $connection->session ??= $connection->quic instanceof QuicConnection
+   239   136x                  ? new Http3Session($connection->quic, new Encoder($this->credentials), onLimit: fn() => $this->share($connection), kick: $connection->closing, budget: $connection->budget)
+   240   244x                  : new Session($connection, new Hpack(credentials: $this->credentials), onLimit: fn() => $this->share($connection));
+   241     1x          } catch (Throwable $error) {
+   242     1x              $connection->close();
    243
+   244     1x              throw $error;
    245                 }
    246             }
    247
+   248   670x      private function mayShare(string $origin): bool
    249             {
+   250   670x          return $this->http2 === Http2::PriorKnowledge || (($this->http2 === Http2::Negotiate || $this->http3 !== Http3::Off) && str_starts_with($origin, 'https://'));
    251             }
    252
+   253   369x      private function session(Connection $connection): ?Multiplexed
    254             {
+   255   369x          $session = $connection->session;
    256
+   257   369x          return $connection->reusable && $session instanceof Multiplexed && !$session->closed() && !$session->draining() ? $session : null;
    258             }
    259
+   260   670x      private function stream(string $origin, ?Connection $avoid): ?Connection
    261             {
+   262   670x          $this->sweep();
    263
+   264   670x          foreach ($this->shared[$origin] ?? [] as $id => $connection) {
+   265    81x              if ($connection === $avoid) {
+   266    13x                  continue;
    267                     }
    268
+   269    69x              if ($this->unused($connection) && !$connection->alive()) {
+   270     6x                  $this->discardIfStillUnused($connection);
    271
+   272     6x                  continue;
    273                     }
    274
+   275    64x              $session = $this->session($connection);
    276
+   277    64x              if (!$session instanceof Multiplexed || $this->streams[$id] >= $session->limit()) {
+   278    12x                  continue;
    279                     }
    280
+   281    54x              ++$this->streams[$id];
    282
+   283    54x              return $connection;
    284                 }
    285
+   286   670x          return null;
    287             }
    288
+   289   373x      private function share(Connection $connection): void
    290             {
+   291   373x          $id = spl_object_id($connection);
    292
+   293   373x          foreach ($this->waiting[$connection->origin] ?? [] as $key => $waiter) {
+   294    19x              $session = $this->session($connection);
    295
+   296    19x              if (!$session instanceof Multiplexed || $this->streams[$id] >= $session->limit()) {
+   297     7x                  return;
    298                     }
    299
+   300    19x              if ($waiter[1] || $waiter[2] === $connection) {
+   301     2x                  continue;
    302                     }
    303
+   304    18x              unset($this->waiting[$connection->origin][$key]);
+   305    18x              ++$this->streams[$id];
+   306    18x              $this->handed[$key] = $connection;
+   307    18x              $waiter[0]->wake();
    308                 }
    309             }
    310
+   311   526x      private function trim(): void
    312             {
+   313   526x          $open = count($this->idle);
    314
+   315   526x          foreach ($this->shared as $connections) {
+   316   341x              $open += count($connections);
    317                 }
    318
+   319   526x          if ($open <= self::TOTAL) {
+   320   526x              return;
    321                 }
    322
+   323     3x          $idle = [...$this->idle, ...array_filter(array_merge(...array_values($this->shared)), fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0)];
+   324     3x          $since = array_map(static fn(Connection $connection): int => $connection->idleSince, $idle);
+   325     3x          asort($since);
    326
+   327     3x          foreach (array_slice(array_keys($since), 0, max(0, count($since) - self::TOTAL)) as $key) {
+   328     2x              $index = array_search($idle[$key], $this->idle, true);
+   329     2x              $index === false ? $this->discard($idle[$key]) : $this->evict($index);
    330                 }
    331             }
    332
+   333    10x      private function discardIfStillUnused(Connection $connection): void
    334             {
+   335    10x          if ($this->unused($connection)) {
+   336     8x              $this->discard($connection);
    337                 }
    338             }
    339
+   340    69x      private function unused(Connection $connection): bool
    341             {
+   342    69x          return ($this->streams[spl_object_id($connection)] ?? null) === 0;
    343             }
    344
    345             /** @return list<Connection> */
+   346    44x      private function stalled(string $origin): array
    347             {
+   348    44x          return array_values(array_filter($this->shared[$origin] ?? [], fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0 && $this->session($connection)?->limit() === 0));
    349             }
    350
+   351    44x      private function wait(string $origin, Deadline $deadline, bool $fresh, ?Connection $avoid): ?Connection
    352             {
+   353    44x          $condition = new Condition();
+   354    44x          $id = spl_object_id($condition);
+   355    44x          $this->waiting[$origin][$id] = [$condition, $fresh, $avoid];
+   356    44x          $waited = false;
    357
    358                 try {
    359                     do {
+   360    44x                  $stalled = $this->stalled($origin);
+   361    44x                  $condition->wait($stalled !== [] ? min($deadline->remaining(), self::POLL) : $deadline->remaining());
    362
+   363    41x                  foreach ($stalled as $connection) {
+   364     7x                      if ($this->unused($connection) && !$connection->alive()) {
+   365     4x                          $this->discardIfStillUnused($connection);
    366                             }
    367                         }
+   368    41x              } while (!isset($this->handed[$id]) && !$deadline->passed());
    369
+   370    41x              $waited = true;
    371                 } finally {
+   372    44x              $given = $this->claim($origin, $id);
    373
+   374    44x              if (!$waited) {
+   375     3x                  $this->giveBack($origin, $given);
    376                     }
    377                 }
    378
+   379    41x          if ($given instanceof Failure) {
+   380     2x              throw $given;
    381                 }
    382
+   383    39x          if ($given !== null && !$deadline->passed()) {
+   384    31x              return $given === true ? null : $given;
    385                 }
    386
+   387    13x          $this->giveBack($origin, $given);
    388
+   389    13x          throw new Failure(NetworkFailure::Timeout, sprintf('no connection to %s became free before the timeout passed', $origin));
    390             }
    391
+   392    44x      private function claim(string $origin, int $id): Connection|Failure|true|null
    393             {
+   394    44x          unset($this->waiting[$origin][$id]);
    395
+   396    44x          if (($this->waiting[$origin] ?? null) === []) {
+   397    42x              unset($this->waiting[$origin]);
    398                 }
    399
+   400    44x          $given = $this->handed[$id] ?? null;
+   401    44x          unset($this->handed[$id]);
    402
+   403    44x          return $given;
    404             }
    405
+   406    16x      private function giveBack(string $origin, Connection|Failure|true|null $given): void
    407             {
+   408    16x          if ($given instanceof Connection) {
+   409     1x              $given->shared() ? $this->finished($given) : $this->release($given);
+   410    15x          } elseif ($given === true) {
+   411     1x              $this->vacate($origin);
    412                 }
    413             }
    414
+   415   371x      private function hand(string $origin, Connection|Failure|true $what): bool
    416             {
+   417   371x          foreach ($this->waiting[$origin] ?? [] as $id => $waiter) {
+   418    17x              unset($this->waiting[$origin][$id]);
    419
+   420    17x              if ($waiter[1] && $what instanceof Connection) {
+   421     1x                  $what->close();
+   422     1x                  $what = true;
    423                     }
    424
+   425    17x              $this->handed[$id] = $what;
+   426    17x              $waiter[0]->wake();
    427
+   428    17x              return true;
    429                 }
    430
+   431   362x          return false;
    432             }
    433
+   434   679x      private function sweep(): void
    435             {
+   436   679x          $kept = [];
    437
+   438   679x          foreach ($this->idle as $connection) {
+   439    54x              if ($connection->idleFor() > $this->idleSeconds) {
+   440     2x                  $this->discard($connection);
    441                     } else {
+   442    53x                  $kept[] = $connection;
    443                     }
    444                 }
    445
+   446   679x          $this->idle = $kept;
    447
+   448   679x          foreach ($this->shared as $connections) {
+   449    86x              foreach ($connections as $id => $connection) {
+   450    86x                  if ($this->streams[$id] === 0 && $connection->idleFor() > $this->idleSeconds) {
+   451     1x                      $this->discard($connection);
    452                         }
    453                     }
    454                 }
    455             }
    456
+   457     3x      private function evict(int $index): void
    458             {
+   459     3x          $connection = $this->idle[$index];
+   460     3x          array_splice($this->idle, $index, 1);
+   461     3x          $this->discard($connection);
    462             }
    463         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
