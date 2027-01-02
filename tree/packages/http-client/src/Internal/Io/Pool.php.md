[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Pool.php`

# `packages/http-client/src/Internal/Io/Pool.php`

**100.0%** of lines covered: 194 of 194.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Io/Pool.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
+    52   726x      public function __construct(private readonly float $idleSeconds = 30, private readonly int $perOrigin = 8, private readonly Http2 $http2 = Http2::Off, private readonly array $credentials = [], private readonly Http3 $http3 = Http3::Off) {}
     53
+    54   683x      public function acquire(string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
     55             {
+    56   683x          if (!$fresh) {
+    57   683x              $available = $this->stream($origin, $avoid) ?? $this->take($origin);
     58
+    59   683x              if ($available instanceof Connection) {
+    60    83x                  return $available;
     61                     }
+    62    24x          } elseif (($this->open[$origin] ?? 0) >= $this->perOrigin) {
+    63     7x              $this->spare($origin);
     64                 }
     65
+    66   683x          if (($fresh || !isset($this->pending[$origin])) && ($this->open[$origin] ?? 0) < $this->perOrigin) {
+    67   683x              $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
     68
+    69   683x              if (!$fresh && ($this->sharing[$origin] ?? true) && $this->mayShare($origin)) {
+    70   406x                  $this->pending[$origin] = true;
     71                     }
     72
+    73   683x              return null;
     74                 }
     75
+    76    44x          return $this->wait($origin, $deadline, $fresh, $avoid);
     77             }
     78
+    79   638x      public function opened(Connection $connection): void
     80             {
+    81   638x          $session = $connection->shared() ? $this->sessionFor($connection) : null;
+    82   637x          $origin = $connection->origin;
+    83   637x          unset($this->pending[$origin]);
+    84   637x          $this->sharing[$origin] = $connection->shared();
     85
+    86   637x          if (!$session instanceof Multiplexed) {
+    87   267x              while (($this->open[$origin] ?? 0) < $this->perOrigin && $this->hand($origin, true)) {
+    88     1x                  $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
     89                     }
     90
+    91   267x              return;
     92                 }
     93
+    94   373x          $this->shared[$origin][spl_object_id($connection)] = $connection;
+    95   373x          $this->streams[spl_object_id($connection)] = 1;
+    96   373x          $session->alive();
+    97   373x          $this->share($connection);
     98             }
     99
+   100    41x      public function failed(string $origin, ?Failure $failure = null): void
    101             {
+   102    41x          if (isset($this->pending[$origin]) && $failure instanceof Failure) {
+   103    25x              foreach ($this->waiting[$origin] ?? [] as $id => $waiter) {
+   104     2x                  $this->handed[$id] = $failure;
+   105     2x                  $waiter[0]->wake();
    106                     }
    107
+   108    25x              unset($this->waiting[$origin]);
    109                 }
    110
+   111    41x          unset($this->pending[$origin]);
+   112    41x          $this->vacate($origin);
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
+   136   692x      public function take(string $origin): ?Connection
    137             {
+   138   692x          $this->sweep();
    139
+   140   692x          for ($i = count($this->idle) - 1; $i >= 0; --$i) {
+   141    49x              $connection = $this->idle[$i];
    142
+   143    49x              if ($connection->origin !== $origin) {
+   144    12x                  continue;
    145                     }
    146
+   147    42x              array_splice($this->idle, $i, 1);
    148
+   149    42x              if ($connection->alive()) {
+   150    39x                  return $connection;
    151                     }
    152
+   153     3x              $this->discard($connection);
    154                 }
    155
+   156   690x          return null;
    157             }
    158
+   159   233x      public function release(Connection $connection): void
    160             {
+   161   233x          if (!$connection->reusable) {
+   162    49x              $this->discard($connection);
    163
+   164    49x              return;
    165                 }
    166
+   167   193x          $connection->idle();
    168
+   169   193x          if ($this->hand($connection->origin, $connection)) {
+   170     8x              return;
    171                 }
    172
+   173   191x          $this->sweep();
+   174   191x          $oldest = 0;
+   175   191x          $sameOrigin = 0;
    176
+   177   191x          foreach ($this->idle as $index => $idle) {
+   178    20x              if ($idle->origin !== $connection->origin) {
+   179     8x                  continue;
    180                     }
    181
+   182    12x              if ($sameOrigin === 0) {
+   183    12x                  $oldest = $index;
    184                     }
    185
+   186    12x              ++$sameOrigin;
    187                 }
    188
+   189   191x          if ($sameOrigin >= $this->perOrigin) {
+   190     1x              $this->evict($oldest);
    191                 }
    192
+   193   191x          $this->idle[] = $connection;
+   194   191x          $this->trim();
    195             }
    196
+   197   199x      public function discard(Connection $connection): void
    198             {
+   199   199x          $id = spl_object_id($connection);
+   200   199x          $held = !$connection->shared() || isset($this->shared[$connection->origin][$id]);
+   201   199x          unset($this->shared[$connection->origin][$id], $this->streams[$id]);
    202
+   203   199x          if (($this->shared[$connection->origin] ?? null) === []) {
+   204    65x              unset($this->shared[$connection->origin]);
    205                 }
    206
+   207   199x          $connection->close();
    208
+   209   199x          if ($held) {
+   210   199x              $this->vacate($connection->origin);
    211                 }
    212             }
    213
+   214   243x      public function vacate(string $origin): void
    215             {
+   216   243x          if (!isset($this->pending[$origin]) && $this->hand($origin, true)) {
+   217     8x              return;
    218                 }
    219
+   220   236x          $open = ($this->open[$origin] ?? 0) - 1;
    221
+   222   236x          if ($open > 0) {
+   223    12x              $this->open[$origin] = $open;
    224                 } else {
+   225   228x              unset($this->open[$origin]);
    226                 }
    227             }
    228
+   229     7x      private function spare(string $origin): void
    230             {
+   231     7x          foreach ($this->shared[$origin] ?? [] as $id => $connection) {
+   232     2x              if ($this->streams[$id] === 0) {
+   233     1x                  $this->discard($connection);
    234
+   235     1x                  return;
    236                     }
    237                 }
    238
+   239     6x          foreach ($this->idle as $index => $connection) {
+   240     1x              if ($connection->origin === $origin) {
+   241     1x                  $this->evict($index);
    242
+   243     1x                  return;
    244                     }
    245                 }
    246             }
    247
+   248   374x      private function sessionFor(Connection $connection): Multiplexed
    249             {
    250                 try {
+   251   374x              return $connection->session ??= $connection->quic instanceof QuicConnection
+   252   136x                  ? new Http3Session($connection->quic, new Encoder($this->credentials), onLimit: fn() => $this->share($connection), kick: $connection->kick, budget: $connection->budget)
+   253   244x                  : new Session($connection, new Hpack(credentials: $this->credentials), onLimit: fn() => $this->share($connection));
+   254     1x          } catch (Throwable $error) {
+   255     1x              $connection->close();
    256
+   257     1x              throw $error;
    258                 }
    259             }
    260
+   261   683x      private function mayShare(string $origin): bool
    262             {
+   263   683x          return $this->http2 === Http2::PriorKnowledge || (($this->http2 === Http2::Negotiate || $this->http3 !== Http3::Off) && str_starts_with($origin, 'https://'));
    264             }
    265
+   266   369x      private function session(Connection $connection): ?Multiplexed
    267             {
+   268   369x          $session = $connection->session;
    269
+   270   369x          return $connection->reusable && $session instanceof Multiplexed && !$session->closed() && !$session->draining() ? $session : null;
    271             }
    272
+   273   683x      private function stream(string $origin, ?Connection $avoid): ?Connection
    274             {
+   275   683x          $this->sweep();
    276
+   277   683x          foreach ($this->shared[$origin] ?? [] as $id => $connection) {
+   278    80x              if ($connection === $avoid) {
+   279    13x                  continue;
    280                     }
    281
+   282    68x              if ($this->unused($connection) && !$connection->alive()) {
+   283     6x                  $this->discardIfStillUnused($connection);
    284
+   285     6x                  continue;
    286                     }
    287
+   288    63x              $session = $this->session($connection);
    289
+   290    63x              if (!$session instanceof Multiplexed || $this->streams[$id] >= $session->limit()) {
+   291    12x                  continue;
    292                     }
    293
+   294    53x              ++$this->streams[$id];
    295
+   296    53x              return $connection;
    297                 }
    298
+   299   683x          return null;
    300             }
    301
+   302   373x      private function share(Connection $connection): void
    303             {
+   304   373x          $id = spl_object_id($connection);
    305
+   306   373x          foreach ($this->waiting[$connection->origin] ?? [] as $key => $waiter) {
+   307    19x              $session = $this->session($connection);
    308
+   309    19x              if (!$session instanceof Multiplexed || $this->streams[$id] >= $session->limit()) {
+   310     7x                  return;
    311                     }
    312
+   313    19x              if ($waiter[1] || $waiter[2] === $connection) {
+   314     2x                  continue;
    315                     }
    316
+   317    18x              unset($this->waiting[$connection->origin][$key]);
+   318    18x              ++$this->streams[$id];
+   319    18x              $this->handed[$key] = $connection;
+   320    18x              $waiter[0]->wake();
    321                 }
    322             }
    323
+   324   530x      private function trim(): void
    325             {
+   326   530x          $open = count($this->idle);
    327
+   328   530x          foreach ($this->shared as $connections) {
+   329   341x              $open += count($connections);
    330                 }
    331
+   332   530x          if ($open <= self::TOTAL) {
+   333   530x              return;
    334                 }
    335
+   336     3x          $idle = [...$this->idle, ...array_filter(array_merge(...array_values($this->shared)), fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0)];
+   337     3x          $since = array_map(static fn(Connection $connection): int => $connection->idleSince, $idle);
+   338     3x          asort($since);
    339
+   340     3x          foreach (array_slice(array_keys($since), 0, max(0, count($since) - self::TOTAL)) as $key) {
+   341     2x              $index = array_search($idle[$key], $this->idle, true);
+   342     2x              $index === false ? $this->discard($idle[$key]) : $this->evict($index);
    343                 }
    344             }
    345
+   346    10x      private function discardIfStillUnused(Connection $connection): void
    347             {
+   348    10x          if ($this->unused($connection)) {
+   349     8x              $this->discard($connection);
    350                 }
    351             }
    352
+   353    68x      private function unused(Connection $connection): bool
    354             {
+   355    68x          return ($this->streams[spl_object_id($connection)] ?? null) === 0;
    356             }
    357
    358             /** @return list<Connection> */
+   359    44x      private function stalled(string $origin): array
    360             {
+   361    44x          return array_values(array_filter($this->shared[$origin] ?? [], fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0 && $this->session($connection)?->limit() === 0));
    362             }
    363
+   364    44x      private function wait(string $origin, Deadline $deadline, bool $fresh, ?Connection $avoid): ?Connection
    365             {
+   366    44x          $condition = new Condition();
+   367    44x          $id = spl_object_id($condition);
+   368    44x          $this->waiting[$origin][$id] = [$condition, $fresh, $avoid];
+   369    44x          $waited = false;
    370
    371                 try {
    372                     do {
+   373    44x                  $stalled = $this->stalled($origin);
+   374    44x                  $condition->wait($stalled !== [] ? min($deadline->remaining(), self::POLL) : $deadline->remaining());
    375
+   376    41x                  foreach ($stalled as $connection) {
+   377     7x                      if ($this->unused($connection) && !$connection->alive()) {
+   378     4x                          $this->discardIfStillUnused($connection);
    379                             }
    380                         }
+   381    41x              } while (!isset($this->handed[$id]) && !$deadline->passed());
    382
+   383    41x              $waited = true;
    384                 } finally {
+   385    44x              $given = $this->claim($origin, $id);
    386
+   387    44x              if (!$waited) {
+   388     3x                  $this->giveBack($origin, $given);
    389                     }
    390                 }
    391
+   392    41x          if ($given instanceof Failure) {
+   393     2x              throw $given;
    394                 }
    395
+   396    39x          if ($given !== null && !$deadline->passed()) {
+   397    31x              return $given === true ? null : $given;
    398                 }
    399
+   400    13x          $this->giveBack($origin, $given);
    401
+   402    13x          throw new Failure(NetworkFailure::Timeout, sprintf('no connection to %s became free before the timeout passed', $origin));
    403             }
    404
+   405    44x      private function claim(string $origin, int $id): Connection|Failure|true|null
    406             {
+   407    44x          unset($this->waiting[$origin][$id]);
    408
+   409    44x          if (($this->waiting[$origin] ?? null) === []) {
+   410    42x              unset($this->waiting[$origin]);
    411                 }
    412
+   413    44x          $given = $this->handed[$id] ?? null;
+   414    44x          unset($this->handed[$id]);
    415
+   416    44x          return $given;
    417             }
    418
+   419    16x      private function giveBack(string $origin, Connection|Failure|true|null $given): void
    420             {
+   421    16x          if ($given instanceof Connection) {
+   422     1x              $given->shared() ? $this->finished($given) : $this->release($given);
+   423    15x          } elseif ($given === true) {
+   424     1x              $this->vacate($origin);
    425                 }
    426             }
    427
+   428   384x      private function hand(string $origin, Connection|Failure|true $what): bool
    429             {
+   430   384x          foreach ($this->waiting[$origin] ?? [] as $id => $waiter) {
+   431    17x              unset($this->waiting[$origin][$id]);
    432
+   433    17x              if ($waiter[1] && $what instanceof Connection) {
+   434     1x                  $what->close();
+   435     1x                  $what = true;
    436                     }
    437
+   438    17x              $this->handed[$id] = $what;
+   439    17x              $waiter[0]->wake();
    440
+   441    17x              return true;
    442                 }
    443
+   444   375x          return false;
    445             }
    446
+   447   692x      private function sweep(): void
    448             {
+   449   692x          $now = hrtime(true);
+   450   692x          $kept = [];
    451
+   452   692x          foreach ($this->idle as $connection) {
+   453    56x              if ((float) ($now - $connection->idleSince) / 1e9 > $this->idleSeconds) {
+   454     2x                  $this->discard($connection);
    455                     } else {
+   456    55x                  $kept[] = $connection;
    457                     }
    458                 }
    459
+   460   692x          $this->idle = $kept;
    461
+   462   692x          foreach ($this->shared as $connections) {
+   463    85x              foreach ($connections as $id => $connection) {
+   464    85x                  if ($this->streams[$id] === 0 && (float) ($now - $connection->idleSince) / 1e9 > $this->idleSeconds) {
+   465     1x                      $this->discard($connection);
    466                         }
    467                     }
    468                 }
    469             }
    470
+   471     3x      private function evict(int $index): void
    472             {
+   473     3x          $connection = $this->idle[$index];
+   474     3x          array_splice($this->idle, $index, 1);
+   475     3x          $this->discard($connection);
    476             }
    477         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
