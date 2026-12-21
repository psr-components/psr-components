[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Pool.php`

# `packages/http-client/src/Internal/Io/Pool.php`

**100.0%** of lines covered: 175 of 175.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Io/Pool.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Io;
      6
      7         use Fiber;
      8         use LogicException;
      9         use PsrComponents\Http\Client\Http2;
     10         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     11         use PsrComponents\Http\Client\Internal\Http2\Session;
     12         use PsrComponents\Http\Client\NetworkFailure;
     13         use Throwable;
     14
     15         /**
     16          * @internal
     17          */
     18         final class Pool
     19         {
     20             private const int TOTAL = 64;
     21
     22             private const float POLL = 0.05;
     23
     24             /** @var list<Connection> */
     25             private array $idle = [];
     26
     27             /** @var array<string, array<int, Connection>> */
     28             private array $shared = [];
     29
     30             /** @var array<int, int> */
     31             private array $streams = [];
     32
     33             /** @var array<string, int> */
     34             private array $open = [];
     35
     36             /** @var array<string, string> */
     37             private array $protocols = [];
     38
     39             /** @var array<string, true> */
     40             private array $pending = [];
     41
     42             /**
     43              * @var array<string, array<int, array{Fiber, Loop, bool, ?Connection}>>
     44              * @psalm-var array<string, array<int, array{Fiber, Loop, bool, ?Connection}>>
     45              * @phpstan-var array<string, array<int, array{Fiber<mixed, mixed, mixed, mixed>, Loop, bool, ?Connection}>>
     46              */
     47             private array $waiting = [];
     48
     49             /** @var array<int, Connection|Failure|true> */
     50             private array $handed = [];
     51
     52             /** @param list<string> $credentials */
+    53   496x      public function __construct(private readonly float $idleSeconds = 30, private readonly int $perOrigin = 8, private readonly Http2 $http2 = Http2::Off, private readonly array $credentials = []) {}
     54
+    55   460x      public function acquire(string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
     56             {
+    57   460x          if (!$fresh) {
+    58   460x              $available = $this->stream($origin, $avoid) ?? $this->take($origin);
     59
+    60   460x              if ($available instanceof Connection) {
+    61    68x                  return $available;
     62                     }
+    63    17x          } elseif (($this->open[$origin] ?? 0) >= $this->perOrigin) {
+    64     4x              $this->spare($origin);
     65                 }
     66
+    67   460x          if (($fresh || !isset($this->pending[$origin])) && ($this->open[$origin] ?? 0) < $this->perOrigin) {
+    68   460x              $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
     69
+    70   460x              if (!$fresh && ($this->protocols[$origin] ?? '2') === '2' && $this->mayShare($origin)) {
+    71   223x                  $this->pending[$origin] = true;
     72                     }
     73
+    74   460x              return null;
     75                 }
     76
+    77    28x          return $this->wait($origin, $deadline, $fresh, $avoid);
     78             }
     79
+    80   437x      public function opened(Connection $connection): void
     81             {
+    82   437x          $origin = $connection->origin;
+    83   437x          unset($this->pending[$origin]);
+    84   437x          $this->protocols[$origin] = $connection->protocol;
     85
+    86   437x          if ($connection->protocol !== '2') {
+    87   228x              while (($this->open[$origin] ?? 0) < $this->perOrigin && $this->hand($origin, true)) {
+    88     1x                  $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
     89                     }
     90
+    91   228x              return;
     92                 }
     93
+    94   209x          $connection->session ??= new Session($connection, new Hpack(credentials: $this->credentials), onLimit: fn() => $this->share($connection));
+    95   209x          $this->shared[$origin][spl_object_id($connection)] = $connection;
+    96   209x          $this->streams[spl_object_id($connection)] = 1;
+    97   209x          $connection->session->alive();
+    98   209x          $this->share($connection);
     99             }
    100
+   101    15x      public function failed(string $origin, ?Failure $failure = null): void
    102             {
+   103    15x          if (isset($this->pending[$origin]) && $failure instanceof Failure) {
+   104     8x              foreach ($this->waiting[$origin] ?? [] as $id => [$fiber, $loop]) {
+   105     1x                  $this->handed[$id] = $failure;
+   106     1x                  $loop->wake($fiber);
    107                     }
    108
+   109     8x              unset($this->waiting[$origin]);
    110                 }
    111
+   112    15x          unset($this->pending[$origin]);
+   113    15x          $this->vacate($origin);
    114             }
    115
+   116   206x      public function finished(Connection $connection): void
    117             {
+   118   206x          $id = spl_object_id($connection);
+   119   206x          $this->streams[$id] = max(0, ($this->streams[$id] ?? 1) - 1);
+   120   206x          $usable = $this->session($connection) instanceof Session;
    121
+   122   206x          if ($usable && $this->streams[$id] === 0) {
+   123   186x              $connection->idle();
    124                 }
    125
+   126   206x          $this->share($connection);
    127
+   128   206x          if ($this->streams[$id] > 0 || ($usable && !array_any($this->waiting[$connection->origin] ?? [], static fn(array $waiter): bool => $waiter[2]))) {
+   129   185x              $this->trim();
    130
+   131   185x              return;
    132                 }
    133
+   134    31x          $this->discard($connection);
    135             }
    136
+   137   469x      public function take(string $origin): ?Connection
    138             {
+   139   469x          $this->sweep();
    140
+   141   469x          for ($i = count($this->idle) - 1; $i >= 0; --$i) {
+   142    44x              $connection = $this->idle[$i];
    143
+   144    44x              if ($connection->origin !== $origin) {
+   145     9x                  continue;
    146                     }
    147
+   148    38x              array_splice($this->idle, $i, 1);
    149
+   150    38x              if ($connection->alive()) {
+   151    35x                  return $connection;
    152                     }
    153
+   154     3x              $this->discard($connection);
    155                 }
    156
+   157   467x          return null;
    158             }
    159
+   160   210x      public function release(Connection $connection): void
    161             {
+   162   210x          if (!$connection->reusable) {
+   163    48x              $this->discard($connection);
    164
+   165    48x              return;
    166                 }
    167
+   168   171x          $connection->idle();
    169
+   170   171x          if ($this->hand($connection->origin, $connection)) {
+   171     8x              return;
    172                 }
    173
+   174   170x          $this->sweep();
+   175   170x          $sameOrigin = array_keys(array_filter($this->idle, static fn(Connection $idle): bool => $idle->origin === $connection->origin));
    176
+   177   170x          if (count($sameOrigin) >= $this->perOrigin) {
+   178     1x              $this->evict($sameOrigin[0]);
    179                 }
    180
+   181   170x          $this->idle[] = $connection;
+   182   170x          $this->trim();
    183             }
    184
+   185   150x      public function discard(Connection $connection): void
    186             {
+   187   150x          $id = spl_object_id($connection);
+   188   150x          unset($this->shared[$connection->origin][$id], $this->streams[$id]);
    189
+   190   150x          if (($this->shared[$connection->origin] ?? null) === []) {
+   191    36x              unset($this->shared[$connection->origin]);
    192                 }
    193
+   194   150x          $connection->close();
+   195   150x          $this->vacate($connection->origin);
    196             }
    197
+   198   169x      public function vacate(string $origin): void
    199             {
+   200   169x          if (!isset($this->pending[$origin]) && $this->hand($origin, true)) {
+   201     4x              return;
    202                 }
    203
+   204   166x          $open = ($this->open[$origin] ?? 0) - 1;
    205
+   206   166x          if ($open > 0) {
+   207     8x              $this->open[$origin] = $open;
    208                 } else {
+   209   160x              unset($this->open[$origin]);
    210                 }
    211             }
    212
+   213     4x      private function spare(string $origin): void
    214             {
+   215     4x          foreach ($this->shared[$origin] ?? [] as $id => $connection) {
+   216     2x              if ($this->streams[$id] === 0) {
+   217     1x                  $this->discard($connection);
    218
+   219     1x                  return;
    220                     }
    221                 }
    222
+   223     3x          foreach ($this->idle as $index => $connection) {
+   224     1x              if ($connection->origin === $origin) {
+   225     1x                  $this->evict($index);
    226
+   227     1x                  return;
    228                     }
    229                 }
    230             }
    231
+   232   460x      private function mayShare(string $origin): bool
    233             {
+   234   460x          return $this->http2 === Http2::PriorKnowledge || ($this->http2 === Http2::Negotiate && str_starts_with($origin, 'https://'));
    235             }
    236
+   237   207x      private function session(Connection $connection): ?Session
    238             {
+   239   207x          $session = $connection->session;
    240
+   241   207x          return $connection->reusable && $session instanceof Session && !$session->closed() && !$session->draining() ? $session : null;
    242             }
    243
+   244   460x      private function stream(string $origin, ?Connection $avoid): ?Connection
    245             {
+   246   460x          $this->sweep();
    247
+   248   460x          foreach ($this->shared[$origin] ?? [] as $id => $connection) {
+   249    59x              if ($connection === $avoid) {
+   250    10x                  continue;
    251                     }
    252
+   253    52x              if ($this->streams[$id] === 0 && !$connection->alive()) {
+   254     4x                  $this->discard($connection);
    255
+   256     4x                  continue;
    257                     }
    258
+   259    48x              $session = $this->session($connection);
    260
+   261    48x              if (!$session instanceof Session || $this->streams[$id] >= $session->limit()) {
+   262     8x                  continue;
    263                     }
    264
+   265    42x              ++$this->streams[$id];
    266
+   267    42x              return $connection;
    268                 }
    269
+   270   460x          return null;
    271             }
    272
+   273   209x      private function share(Connection $connection): void
    274             {
+   275   209x          $id = spl_object_id($connection);
    276
+   277   209x          foreach ($this->waiting[$connection->origin] ?? [] as $waiter => [$fiber, $loop, $fresh, $avoid]) {
+   278    11x              $session = $this->session($connection);
    279
+   280    11x              if (!$session instanceof Session || $this->streams[$id] >= $session->limit()) {
+   281     2x                  return;
    282                     }
    283
+   284    11x              if ($fresh || $avoid === $connection) {
+   285     1x                  continue;
    286                     }
    287
+   288    10x              unset($this->waiting[$connection->origin][$waiter]);
+   289    10x              ++$this->streams[$id];
+   290    10x              $this->handed[$waiter] = $connection;
+   291    10x              $loop->wake($fiber);
    292                 }
    293             }
    294
+   295   355x      private function trim(): void
    296             {
+   297   355x          $open = count($this->idle);
    298
+   299   355x          foreach ($this->shared as $connections) {
+   300   186x              $open += count($connections);
    301                 }
    302
+   303   355x          if ($open <= self::TOTAL) {
+   304   355x              return;
    305                 }
    306
+   307     3x          $idle = [...$this->idle, ...array_filter(array_merge(...array_values($this->shared)), fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0)];
+   308     3x          $ages = array_map(static fn(Connection $connection): float => $connection->idleFor(), $idle);
+   309     3x          arsort($ages);
    310
+   311     3x          foreach (array_slice(array_keys($ages), 0, max(0, count($ages) - self::TOTAL)) as $key) {
+   312     2x              $index = array_search($idle[$key], $this->idle, true);
+   313     2x              $index === false ? $this->discard($idle[$key]) : $this->evict($index);
    314                 }
    315             }
    316
    317             /** @return list<Connection> */
+   318    28x      private function stalled(string $origin): array
    319             {
+   320    28x          return array_values(array_filter($this->shared[$origin] ?? [], fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0 && $this->session($connection)?->limit() === 0));
    321             }
    322
+   323    28x      private function wait(string $origin, Deadline $deadline, bool $fresh, ?Connection $avoid): ?Connection
    324             {
+   325    28x          $loop = Loop::running();
+   326    28x          $fiber = Fiber::getCurrent() ?? throw new LogicException('A loop wait runs only inside Loop::run().');
+   327    28x          $id = spl_object_id($fiber);
+   328    28x          $this->waiting[$origin][$id] = [$fiber, $loop, $fresh, $avoid];
    329
    330                 try {
    331                     do {
+   332    28x                  $stalled = $this->stalled($origin);
+   333    28x                  $loop->park($stalled === [] ? $deadline : $deadline->earlier(Deadline::in(self::POLL)));
    334
+   335    27x                  foreach ($stalled as $connection) {
+   336     3x                      if (!$connection->alive()) {
+   337     1x                          $this->discard($connection);
    338                             }
    339                         }
+   340    27x              } while (!isset($this->handed[$id]) && !$deadline->passed());
+   341     1x          } catch (Throwable $error) {
+   342     1x              $this->giveBack($origin, $this->claim($origin, $id));
    343
+   344     1x              throw $error;
    345                 }
    346
+   347    27x          $given = $this->claim($origin, $id);
    348
+   349    27x          if ($given instanceof Failure) {
+   350     1x              throw $given;
    351                 }
    352
+   353    26x          if ($given !== null && !$deadline->passed()) {
+   354    20x              return $given === true ? null : $given;
    355                 }
    356
+   357     7x          $this->giveBack($origin, $given);
    358
+   359     7x          throw new Failure(NetworkFailure::Timeout, sprintf('no connection to %s became free before the timeout passed', $origin));
    360             }
    361
+   362    28x      private function claim(string $origin, int $id): Connection|Failure|true|null
    363             {
+   364    28x          unset($this->waiting[$origin][$id]);
    365
+   366    28x          if (($this->waiting[$origin] ?? null) === []) {
+   367    27x              unset($this->waiting[$origin]);
    368                 }
    369
+   370    28x          $given = $this->handed[$id] ?? null;
+   371    28x          unset($this->handed[$id]);
    372
+   373    28x          return $given;
    374             }
    375
+   376     8x      private function giveBack(string $origin, Connection|Failure|true|null $given): void
    377             {
+   378     8x          if ($given instanceof Connection) {
+   379     2x              $given->protocol === '2' ? $this->finished($given) : $this->release($given);
+   380     6x          } elseif ($given === true) {
+   381     1x              $this->vacate($origin);
    382                 }
    383             }
    384
+   385   298x      private function hand(string $origin, Connection|Failure|true $what): bool
    386             {
+   387   298x          foreach ($this->waiting[$origin] ?? [] as $id => [$fiber, $loop, $fresh]) {
+   388    13x              unset($this->waiting[$origin][$id]);
    389
+   390    13x              if ($fresh && $what instanceof Connection) {
+   391     1x                  $what->close();
+   392     1x                  $what = true;
    393                     }
    394
+   395    13x              $this->handed[$id] = $what;
+   396    13x              $loop->wake($fiber);
    397
+   398    13x              return true;
    399                 }
    400
+   401   294x          return false;
    402             }
    403
+   404   469x      private function sweep(): void
    405             {
+   406   469x          $kept = [];
    407
+   408   469x          foreach ($this->idle as $connection) {
+   409    50x              if ($connection->idleFor() > $this->idleSeconds) {
+   410     2x                  $this->discard($connection);
    411                     } else {
+   412    49x                  $kept[] = $connection;
    413                     }
    414                 }
    415
+   416   469x          $this->idle = $kept;
    417
+   418   469x          foreach ($this->shared as $connections) {
+   419    62x              foreach ($connections as $id => $connection) {
+   420    62x                  if ($this->streams[$id] === 0 && $connection->idleFor() > $this->idleSeconds) {
+   421     1x                      $this->discard($connection);
    422                         }
    423                     }
    424                 }
    425             }
    426
+   427     3x      private function evict(int $index): void
    428             {
+   429     3x          $connection = $this->idle[$index];
+   430     3x          array_splice($this->idle, $index, 1);
+   431     3x          $this->discard($connection);
    432             }
    433         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
