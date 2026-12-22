[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Pool.php`

# `packages/http-client/src/Internal/Io/Pool.php`

**100.0%** of lines covered: 181 of 181.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Io/Pool.php) at `ec97527`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
      7         use Fiber;
      8         use LogicException;
      9         use PsrComponents\Http\Client\Http2;
     10         use PsrComponents\Http\Client\Http3;
     11         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     12         use PsrComponents\Http\Client\Internal\Http2\Session;
     13         use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
     14         use PsrComponents\Http\Client\Internal\Http3\Session as Http3Session;
     15         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     16         use PsrComponents\Http\Client\NetworkFailure;
     17         use Throwable;
     18
     19         /**
     20          * @internal
     21          */
     22         final class Pool
     23         {
     24             private const int TOTAL = 64;
     25
     26             private const float POLL = 0.05;
     27
     28             /** @var list<Connection> */
     29             private array $idle = [];
     30
     31             /** @var array<string, array<int, Connection>> */
     32             private array $shared = [];
     33
     34             /** @var array<int, int> */
     35             private array $streams = [];
     36
     37             /** @var array<string, int> */
     38             private array $open = [];
     39
     40             /** @var array<string, bool> */
     41             private array $sharing = [];
     42
     43             /** @var array<string, true> */
     44             private array $pending = [];
     45
     46             /**
     47              * @var array<string, array<int, array{Fiber, Loop, bool, ?Connection}>>
     48              * @psalm-var array<string, array<int, array{Fiber, Loop, bool, ?Connection}>>
     49              * @phpstan-var array<string, array<int, array{Fiber<mixed, mixed, mixed, mixed>, Loop, bool, ?Connection}>>
     50              */
     51             private array $waiting = [];
     52
     53             /** @var array<int, Connection|Failure|true> */
     54             private array $handed = [];
     55
     56             /** @param list<string> $credentials */
+    57   614x      public function __construct(private readonly float $idleSeconds = 30, private readonly int $perOrigin = 8, private readonly Http2 $http2 = Http2::Off, private readonly array $credentials = [], private readonly Http3 $http3 = Http3::Off) {}
     58
+    59   573x      public function acquire(string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
     60             {
+    61   573x          if (!$fresh) {
+    62   573x              $available = $this->stream($origin, $avoid) ?? $this->take($origin);
     63
+    64   573x              if ($available instanceof Connection) {
+    65    75x                  return $available;
     66                     }
+    67    20x          } elseif (($this->open[$origin] ?? 0) >= $this->perOrigin) {
+    68     4x              $this->spare($origin);
     69                 }
     70
+    71   573x          if (($fresh || !isset($this->pending[$origin])) && ($this->open[$origin] ?? 0) < $this->perOrigin) {
+    72   573x              $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
     73
+    74   573x              if (!$fresh && ($this->sharing[$origin] ?? true) && $this->mayShare($origin)) {
+    75   336x                  $this->pending[$origin] = true;
     76                     }
     77
+    78   573x              return null;
     79                 }
     80
+    81    31x          return $this->wait($origin, $deadline, $fresh, $avoid);
     82             }
     83
+    84   542x      public function opened(Connection $connection): void
     85             {
+    86   542x          $session = $connection->shared() ? $this->sessionFor($connection) : null;
+    87   541x          $origin = $connection->origin;
+    88   541x          unset($this->pending[$origin]);
+    89   541x          $this->sharing[$origin] = $connection->shared();
     90
+    91   541x          if (!$session instanceof Multiplexed) {
+    92   228x              while (($this->open[$origin] ?? 0) < $this->perOrigin && $this->hand($origin, true)) {
+    93     1x                  $this->open[$origin] = ($this->open[$origin] ?? 0) + 1;
     94                     }
     95
+    96   228x              return;
     97                 }
     98
+    99   313x          $this->shared[$origin][spl_object_id($connection)] = $connection;
+   100   313x          $this->streams[spl_object_id($connection)] = 1;
+   101   313x          $session->alive();
+   102   313x          $this->share($connection);
    103             }
    104
+   105    24x      public function failed(string $origin, ?Failure $failure = null): void
    106             {
+   107    24x          if (isset($this->pending[$origin]) && $failure instanceof Failure) {
+   108    17x              foreach ($this->waiting[$origin] ?? [] as $id => [$fiber, $loop]) {
+   109     2x                  $this->handed[$id] = $failure;
+   110     2x                  $loop->wake($fiber);
    111                     }
    112
+   113    17x              unset($this->waiting[$origin]);
    114                 }
    115
+   116    24x          unset($this->pending[$origin]);
+   117    24x          $this->vacate($origin);
    118             }
    119
+   120   310x      public function finished(Connection $connection): void
    121             {
+   122   310x          $id = spl_object_id($connection);
+   123   310x          $this->streams[$id] = max(0, ($this->streams[$id] ?? 1) - 1);
+   124   310x          $usable = $this->session($connection) instanceof Multiplexed;
    125
+   126   310x          if ($usable && $this->streams[$id] === 0) {
+   127   286x              $connection->idle();
    128                 }
    129
+   130   310x          $this->share($connection);
    131
+   132   310x          if ($this->streams[$id] > 0 || ($usable && !array_any($this->waiting[$connection->origin] ?? [], static fn(array $waiter): bool => $waiter[2]))) {
+   133   285x              $this->trim();
    134
+   135   285x              return;
    136                 }
    137
+   138    45x          $this->discard($connection);
    139             }
    140
+   141   582x      public function take(string $origin): ?Connection
    142             {
+   143   582x          $this->sweep();
    144
+   145   582x          for ($i = count($this->idle) - 1; $i >= 0; --$i) {
+   146    44x              $connection = $this->idle[$i];
    147
+   148    44x              if ($connection->origin !== $origin) {
+   149     9x                  continue;
    150                     }
    151
+   152    38x              array_splice($this->idle, $i, 1);
    153
+   154    38x              if ($connection->alive()) {
+   155    35x                  return $connection;
    156                     }
    157
+   158     3x              $this->discard($connection);
    159                 }
    160
+   161   580x          return null;
    162             }
    163
+   164   210x      public function release(Connection $connection): void
    165             {
+   166   210x          if (!$connection->reusable) {
+   167    48x              $this->discard($connection);
    168
+   169    48x              return;
    170                 }
    171
+   172   171x          $connection->idle();
    173
+   174   171x          if ($this->hand($connection->origin, $connection)) {
+   175     8x              return;
    176                 }
    177
+   178   170x          $this->sweep();
+   179   170x          $sameOrigin = array_keys(array_filter($this->idle, static fn(Connection $idle): bool => $idle->origin === $connection->origin));
    180
+   181   170x          if (count($sameOrigin) >= $this->perOrigin) {
+   182     1x              $this->evict($sameOrigin[0]);
    183                 }
    184
+   185   170x          $this->idle[] = $connection;
+   186   170x          $this->trim();
    187             }
    188
+   189   165x      public function discard(Connection $connection): void
    190             {
+   191   165x          $id = spl_object_id($connection);
+   192   165x          unset($this->shared[$connection->origin][$id], $this->streams[$id]);
    193
+   194   165x          if (($this->shared[$connection->origin] ?? null) === []) {
+   195    51x              unset($this->shared[$connection->origin]);
    196                 }
    197
+   198   165x          $connection->close();
+   199   165x          $this->vacate($connection->origin);
    200             }
    201
+   202   193x      public function vacate(string $origin): void
    203             {
+   204   193x          if (!isset($this->pending[$origin]) && $this->hand($origin, true)) {
+   205     4x              return;
    206                 }
    207
+   208   190x          $open = ($this->open[$origin] ?? 0) - 1;
    209
+   210   190x          if ($open > 0) {
+   211     9x              $this->open[$origin] = $open;
    212                 } else {
+   213   183x              unset($this->open[$origin]);
    214                 }
    215             }
    216
+   217     4x      private function spare(string $origin): void
    218             {
+   219     4x          foreach ($this->shared[$origin] ?? [] as $id => $connection) {
+   220     2x              if ($this->streams[$id] === 0) {
+   221     1x                  $this->discard($connection);
    222
+   223     1x                  return;
    224                     }
    225                 }
    226
+   227     3x          foreach ($this->idle as $index => $connection) {
+   228     1x              if ($connection->origin === $origin) {
+   229     1x                  $this->evict($index);
    230
+   231     1x                  return;
    232                     }
    233                 }
    234             }
    235
+   236   314x      private function sessionFor(Connection $connection): Multiplexed
    237             {
    238                 try {
+   239   314x              return $connection->session ??= $connection->quic instanceof QuicConnection
+   240   105x                  ? new Http3Session($connection->quic, new Encoder($this->credentials), onLimit: fn() => $this->share($connection))
+   241   209x                  : new Session($connection, new Hpack(credentials: $this->credentials), onLimit: fn() => $this->share($connection));
+   242     1x          } catch (Throwable $error) {
+   243     1x              $connection->close();
    244
+   245     1x              throw $error;
    246                 }
    247             }
    248
+   249   573x      private function mayShare(string $origin): bool
    250             {
+   251   573x          return $this->http2 === Http2::PriorKnowledge || (($this->http2 === Http2::Negotiate || $this->http3 === Http3::Only) && str_starts_with($origin, 'https://'));
    252             }
    253
+   254   311x      private function session(Connection $connection): ?Multiplexed
    255             {
+   256   311x          $session = $connection->session;
    257
+   258   311x          return $connection->reusable && $session instanceof Multiplexed && !$session->closed() && !$session->draining() ? $session : null;
    259             }
    260
+   261   573x      private function stream(string $origin, ?Connection $avoid): ?Connection
    262             {
+   263   573x          $this->sweep();
    264
+   265   573x          foreach ($this->shared[$origin] ?? [] as $id => $connection) {
+   266    68x              if ($connection === $avoid) {
+   267    11x                  continue;
    268                     }
    269
+   270    60x              if ($this->streams[$id] === 0 && !$connection->alive()) {
+   271     5x                  $this->discard($connection);
    272
+   273     5x                  continue;
    274                     }
    275
+   276    55x              $session = $this->session($connection);
    277
+   278    55x              if (!$session instanceof Multiplexed || $this->streams[$id] >= $session->limit()) {
+   279     8x                  continue;
    280                     }
    281
+   282    49x              ++$this->streams[$id];
    283
+   284    49x              return $connection;
    285                 }
    286
+   287   573x          return null;
    288             }
    289
+   290   313x      private function share(Connection $connection): void
    291             {
+   292   313x          $id = spl_object_id($connection);
    293
+   294   313x          foreach ($this->waiting[$connection->origin] ?? [] as $waiter => [$fiber, $loop, $fresh, $avoid]) {
+   295    13x              $session = $this->session($connection);
    296
+   297    13x              if (!$session instanceof Multiplexed || $this->streams[$id] >= $session->limit()) {
+   298     3x                  return;
    299                     }
    300
+   301    13x              if ($fresh || $avoid === $connection) {
+   302     1x                  continue;
    303                     }
    304
+   305    12x              unset($this->waiting[$connection->origin][$waiter]);
+   306    12x              ++$this->streams[$id];
+   307    12x              $this->handed[$waiter] = $connection;
+   308    12x              $loop->wake($fiber);
    309                 }
    310             }
    311
+   312   455x      private function trim(): void
    313             {
+   314   455x          $open = count($this->idle);
    315
+   316   455x          foreach ($this->shared as $connections) {
+   317   286x              $open += count($connections);
    318                 }
    319
+   320   455x          if ($open <= self::TOTAL) {
+   321   455x              return;
    322                 }
    323
+   324     3x          $idle = [...$this->idle, ...array_filter(array_merge(...array_values($this->shared)), fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0)];
+   325     3x          $ages = array_map(static fn(Connection $connection): float => $connection->idleFor(), $idle);
+   326     3x          arsort($ages);
    327
+   328     3x          foreach (array_slice(array_keys($ages), 0, max(0, count($ages) - self::TOTAL)) as $key) {
+   329     2x              $index = array_search($idle[$key], $this->idle, true);
+   330     2x              $index === false ? $this->discard($idle[$key]) : $this->evict($index);
    331                 }
    332             }
    333
    334             /** @return list<Connection> */
+   335    31x      private function stalled(string $origin): array
    336             {
+   337    31x          return array_values(array_filter($this->shared[$origin] ?? [], fn(Connection $connection): bool => $this->streams[spl_object_id($connection)] === 0 && $this->session($connection)?->limit() === 0));
    338             }
    339
+   340    31x      private function wait(string $origin, Deadline $deadline, bool $fresh, ?Connection $avoid): ?Connection
    341             {
+   342    31x          $loop = Loop::running();
+   343    31x          $fiber = Fiber::getCurrent() ?? throw new LogicException('A loop wait runs only inside Loop::run().');
+   344    31x          $id = spl_object_id($fiber);
+   345    31x          $this->waiting[$origin][$id] = [$fiber, $loop, $fresh, $avoid];
    346
    347                 try {
    348                     do {
+   349    31x                  $stalled = $this->stalled($origin);
+   350    31x                  $loop->park($stalled === [] ? $deadline : $deadline->earlier(Deadline::in(self::POLL)));
    351
+   352    30x                  foreach ($stalled as $connection) {
+   353     3x                      if (!$connection->alive()) {
+   354     1x                          $this->discard($connection);
    355                             }
    356                         }
+   357    30x              } while (!isset($this->handed[$id]) && !$deadline->passed());
+   358     1x          } catch (Throwable $error) {
+   359     1x              $this->giveBack($origin, $this->claim($origin, $id));
    360
+   361     1x              throw $error;
    362                 }
    363
+   364    30x          $given = $this->claim($origin, $id);
    365
+   366    30x          if ($given instanceof Failure) {
+   367     2x              throw $given;
    368                 }
    369
+   370    28x          if ($given !== null && !$deadline->passed()) {
+   371    22x              return $given === true ? null : $given;
    372                 }
    373
+   374     7x          $this->giveBack($origin, $given);
    375
+   376     7x          throw new Failure(NetworkFailure::Timeout, sprintf('no connection to %s became free before the timeout passed', $origin));
    377             }
    378
+   379    31x      private function claim(string $origin, int $id): Connection|Failure|true|null
    380             {
+   381    31x          unset($this->waiting[$origin][$id]);
    382
+   383    31x          if (($this->waiting[$origin] ?? null) === []) {
+   384    29x              unset($this->waiting[$origin]);
    385                 }
    386
+   387    31x          $given = $this->handed[$id] ?? null;
+   388    31x          unset($this->handed[$id]);
    389
+   390    31x          return $given;
    391             }
    392
+   393     8x      private function giveBack(string $origin, Connection|Failure|true|null $given): void
    394             {
+   395     8x          if ($given instanceof Connection) {
+   396     2x              $given->shared() ? $this->finished($given) : $this->release($given);
+   397     6x          } elseif ($given === true) {
+   398     1x              $this->vacate($origin);
    399                 }
    400             }
    401
+   402   321x      private function hand(string $origin, Connection|Failure|true $what): bool
    403             {
+   404   321x          foreach ($this->waiting[$origin] ?? [] as $id => [$fiber, $loop, $fresh]) {
+   405    13x              unset($this->waiting[$origin][$id]);
    406
+   407    13x              if ($fresh && $what instanceof Connection) {
+   408     1x                  $what->close();
+   409     1x                  $what = true;
    410                     }
    411
+   412    13x              $this->handed[$id] = $what;
+   413    13x              $loop->wake($fiber);
    414
+   415    13x              return true;
    416                 }
    417
+   418   317x          return false;
    419             }
    420
+   421   582x      private function sweep(): void
    422             {
+   423   582x          $kept = [];
    424
+   425   582x          foreach ($this->idle as $connection) {
+   426    50x              if ($connection->idleFor() > $this->idleSeconds) {
+   427     2x                  $this->discard($connection);
    428                     } else {
+   429    49x                  $kept[] = $connection;
    430                     }
    431                 }
    432
+   433   582x          $this->idle = $kept;
    434
+   435   582x          foreach ($this->shared as $connections) {
+   436    71x              foreach ($connections as $id => $connection) {
+   437    71x                  if ($this->streams[$id] === 0 && $connection->idleFor() > $this->idleSeconds) {
+   438     1x                      $this->discard($connection);
    439                         }
    440                     }
    441                 }
    442             }
    443
+   444     3x      private function evict(int $index): void
    445             {
+   446     3x          $connection = $this->idle[$index];
+   447     3x          array_splice($this->idle, $index, 1);
+   448     3x          $this->discard($connection);
    449             }
    450         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
