[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Streams.php`

# `packages/dns/src/Internal/Streams.php`

**100.0%** of lines covered: 138 of 138.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/dns/src/Internal/Streams.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | added | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Dns\Internal;
      6
      7         use Psr\Clock\ClockInterface;
      8         use PsrComponents\Async\Condition;
      9         use PsrComponents\Async\Exceptions\ConnectionLost;
     10         use PsrComponents\Async\Exceptions\SocketClosed;
     11         use PsrComponents\Async\Exceptions\TimedOut;
     12         use PsrComponents\Async\Net\Connection;
     13         use PsrComponents\Async\Net\Tcp;
     14         use PsrComponents\Dns\Exceptions\ResolverClosed;
     15
     16         /** @internal */
     17         final class Streams
     18         {
     19             private const float IDLE = 10.0;
     20
     21             private bool $closed = false;
     22
     23             private int $process;
     24
     25             /** @var array<string, Connection> */
     26             private array $connections = [];
     27
     28             /** @var array<string, Condition> */
     29             private array $connecting = [];
     30
     31             /** @var array<int, string> */
     32             private array $buffers = [];
     33
     34             /** @var array<int, float> */
     35             private array $used = [];
     36
     37             /** @var array<int, true> */
     38             private array $answered = [];
     39
     40             /** @var array<int, true> */
     41             private array $reading = [];
     42
     43             /** @var array<int, array<int, Condition>> */
     44             private array $waiting = [];
     45
     46             /** @var array<int, array<int, string>> */
     47             private array $replies = [];
     48
     49             /** @var array<int, bool> */
     50             private array $ended = [];
     51
+    52   443x      public function __construct(private readonly ClockInterface $clock)
     53             {
+    54   443x          $this->process = Process::id();
     55             }
     56
+    57    85x      public function exchange(string $address, int $port, int $id, string $query, int $until): ?string
     58             {
+    59    85x          $server = $address . '#' . $port;
     60
     61                 try {
+    62    85x              for ($again = true; ; $again = false) {
+    63    85x                  $connection = $this->connection($server, $address, $port, $until);
     64
+    65    75x                  if (!$connection instanceof Connection) {
+    66     2x                      return null;
     67                         }
     68
+    69    75x                  $reply = $this->converse($server, $connection, $id, $query, $until, $again);
     70
+    71    69x                  if ($reply !== false) {
+    72    69x                      return $reply;
     73                         }
     74                     }
+    75    26x          } catch (TimedOut) {
+    76     2x              return null;
     77                 }
     78             }
     79
+    80    14x      public function partial(): int
     81             {
+    82    14x          return array_sum(array_map(strlen(...), $this->buffers));
     83             }
     84
+    85    31x      public function close(): void
     86             {
+    87    31x          $this->closed = true;
     88
+    89    31x          foreach ($this->connections as $server => $connection) {
+    90     6x              $this->forget($server, $connection);
     91                 }
     92
+    93    31x          foreach ($this->connecting as $connecting) {
+    94     2x              $connecting->wakeAll();
     95                 }
     96
+    97    31x          foreach ($this->waiting as $waiters) {
+    98     2x              foreach ($waiters as $waiter) {
+    99     2x                  $waiter->wake();
    100                     }
    101                 }
    102             }
    103
+   104    85x      private function connection(string $server, string $address, int $port, int $until): ?Connection
    105             {
+   106    85x          while (true) {
+   107    85x              if ($this->closed) {
+   108     2x                  throw new ResolverClosed();
    109                     }
    110
+   111    85x              $this->inherit();
+   112    85x              $now = (float) $this->clock->now()->format('U.u');
+   113    85x              $kept = $this->connections[$server] ?? null;
    114
+   115    85x              if ($kept instanceof Connection) {
+   116    75x                  $line = spl_object_id($kept);
    117
+   118    75x                  if (isset($this->waiting[$line]) || $now - $this->used[$line] < self::IDLE) {
+   119    75x                      $this->used[$line] = $now;
    120
+   121    75x                      return $kept;
    122                         }
    123
+   124     2x                  $this->forget($server, $kept);
    125                     }
    126
+   127    85x              $connecting = $this->connecting[$server] ?? null;
    128
+   129    85x              if (!$connecting instanceof Condition) {
+   130    85x                  $this->connect($server, $address, $port, $until);
+   131    24x              } elseif (!$connecting->wait(self::left($until))) {
+   132     2x                  return null;
    133                     }
    134                 }
    135             }
    136
+   137    85x      private function inherit(): void
    138             {
+   139    85x          $process = Process::id();
    140
+   141    85x          if ($process === $this->process) {
+   142    85x              return;
    143                 }
    144
+   145    10x          foreach ($this->connections as $connection) {
+   146     8x              $line = spl_object_id($connection);
+   147     8x              Inherited::$held[] = $connection;
+   148     8x              unset($this->used[$line]);
    149
+   150     8x              if (!isset($this->waiting[$line])) {
+   151     2x                  unset($this->buffers[$line], $this->answered[$line]);
    152                     }
    153                 }
    154
+   155    10x          $this->connections = [];
+   156    10x          $this->connecting = [];
+   157    10x          $this->process = $process;
    158             }
    159
+   160    85x      private function connect(string $server, string $address, int $port, int $until): void
    161             {
+   162    85x          $process = $this->process;
+   163    85x          $connecting = $this->connecting[$server] = new Condition();
    164
    165                 try {
+   166    85x              $made = Tcp::connect($address, $port, timeout: self::left($until));
    167                 } finally {
+   168    85x              $this->release($server, $connecting);
    169                 }
    170
+   171    77x          if (Process::id() !== $process) {
+   172     2x              Inherited::$held[] = $made;
    173
+   174     2x              return;
    175                 }
    176
+   177    77x          if ($this->closed) {
+   178     2x              $made->close();
    179
+   180     2x              return;
    181                 }
    182
+   183    75x          $line = spl_object_id($made);
+   184    75x          $this->connections[$server] = $made;
+   185    75x          $this->buffers[$line] = '';
+   186    75x          $this->used[$line] = (float) $this->clock->now()->format('U.u');
    187             }
    188
+   189    85x      private function release(string $server, Condition $connecting): void
    190             {
+   191    85x          if (($this->connecting[$server] ?? null) === $connecting) {
+   192    85x              unset($this->connecting[$server]);
    193                 }
    194
+   195    85x          $connecting->wakeAll();
    196             }
    197
+   198    75x      private function converse(string $server, Connection $connection, int $id, string $query, int $until, bool $again): string|false|null
    199             {
+   200    75x          $line = spl_object_id($connection);
+   201    75x          $wire = $id;
    202
+   203    75x          while (isset($this->waiting[$line][$wire])) {
+   204     2x              $wire = random_int(0, 65_535);
    205                 }
    206
+   207    75x          $mine = $this->waiting[$line][$wire] = new Condition();
    208
    209                 try {
    210                     try {
+   211    75x                  $connection->write(pack('nn', strlen($query), $wire) . substr($query, 2), self::left($until));
    212
+   213    75x                  while (!$this->closed) {
+   214    75x                      $reply = $this->replies[$line][$wire] ?? null;
    215
+   216    75x                      if ($reply !== null) {
+   217    69x                          return pack('n', $id) . substr($reply, 2);
    218                             }
    219
+   220    75x                      if (isset($this->ended[$line])) {
+   221     2x                          break;
    222                             }
    223
+   224    75x                      $left = $until - hrtime(true);
    225
+   226    75x                      if ($left <= 0) {
+   227     2x                          return null;
    228                             }
    229
+   230    75x                      if (isset($this->reading[$line])) {
+   231    20x                          if (!$mine->wait($left / 1_000_000_000)) {
+   232     2x                              return null;
    233                                 }
    234
+   235    18x                          continue;
    236                             }
    237
+   238    75x                      $this->reading[$line] = true;
    239
    240                             try {
+   241    75x                          $bytes = $connection->read(65_536, $left / 1_000_000_000);
    242                             } finally {
+   243    75x                          unset($this->reading[$line]);
    244                             }
    245
+   246    71x                      if ($bytes === null) {
+   247     4x                          return null;
    248                             }
    249
+   250    71x                      if ($bytes === '') {
+   251    12x                          break;
    252                             }
    253
+   254    69x                      $this->take($line, $bytes);
    255                         }
+   256     6x              } catch (ConnectionLost|SocketClosed) {
    257                     }
    258
+   259    16x              if ($this->closed) {
+   260     2x                  throw new ResolverClosed();
    261                     }
    262
+   263    14x              $this->lose($server, $connection);
    264
+   265    14x              if ($again && $this->ended[$line]) {
+   266     6x                  return false;
    267                     }
    268
+   269    10x              throw new Lost();
    270                 } finally {
+   271    75x              $this->leave($line, $wire);
    272                 }
    273             }
    274
+   275    69x      private function take(int $line, string $bytes): void
    276             {
+   277    69x          $buffer = ($this->buffers[$line] ?? '') . $bytes;
+   278    69x          $length = strlen($buffer);
+   279    69x          $offset = 0;
    280
+   281    69x          while ($length - $offset >= 2 && $length - $offset - 2 >= ($size = (ord($buffer[$offset]) << 8) | ord($buffer[$offset + 1]))) {
+   282    69x              $wire = $size < 2 ? -1 : (ord($buffer[$offset + 2]) << 8) | ord($buffer[$offset + 3]);
+   283    69x              $waiter = $this->waiting[$line][$wire] ?? null;
    284
+   285    69x              if ($waiter instanceof Condition && !isset($this->replies[$line][$wire])) {
+   286    69x                  $this->replies[$line][$wire] = substr($buffer, $offset + 2, $size);
+   287    69x                  $this->answered[$line] = true;
+   288    69x                  $waiter->wake();
    289                     }
    290
+   291    69x              $offset += 2 + $size;
    292                 }
    293
+   294    69x          $this->buffers[$line] = substr($buffer, $offset);
    295             }
    296
+   297    16x      private function lose(string $server, Connection $connection): void
    298             {
+   299    16x          $line = spl_object_id($connection);
    300
+   301    16x          if (isset($this->ended[$line])) {
+   302     2x              return;
    303                 }
    304
+   305    16x          $this->ended[$line] = isset($this->answered[$line]) && $this->buffers[$line] === '';
+   306    16x          $this->forget($server, $connection);
    307
+   308    16x          foreach ($this->waiting[$line] as $waiter) {
+   309    16x              $waiter->wake();
    310                 }
    311             }
    312
+   313    24x      private function forget(string $server, Connection $connection): void
    314             {
+   315    24x          $line = spl_object_id($connection);
+   316    24x          unset($this->buffers[$line], $this->used[$line], $this->answered[$line]);
    317
+   318    24x          if (($this->connections[$server] ?? null) === $connection) {
+   319    20x              unset($this->connections[$server]);
+   320    20x              $connection->close();
    321                 }
    322             }
    323
+   324    75x      private function leave(int $line, int $wire): void
    325             {
+   326    75x          unset($this->waiting[$line][$wire], $this->replies[$line][$wire]);
    327
+   328    75x          if ($this->waiting[$line] === []) {
+   329    75x              unset($this->waiting[$line], $this->replies[$line], $this->ended[$line]);
    330
+   331    75x              if (!isset($this->used[$line])) {
+   332    20x                  unset($this->buffers[$line], $this->answered[$line]);
    333                     }
    334
+   335    75x              return;
    336                 }
    337
+   338    20x          if (isset($this->reading[$line])) {
+   339     4x              return;
    340                 }
    341
+   342    16x          foreach ($this->waiting[$line] as $other => $waiter) {
+   343    16x              if (!isset($this->replies[$line][$other])) {
+   344    10x                  $waiter->wake();
    345
+   346    10x                  return;
    347                     }
    348                 }
    349             }
    350
+   351    85x      private static function left(int $until): float
    352             {
+   353    85x          return max(0, $until - hrtime(true)) / 1_000_000_000;
    354             }
    355         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
