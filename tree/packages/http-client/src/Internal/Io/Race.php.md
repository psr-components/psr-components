[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Race.php`

# `packages/http-client/src/Internal/Io/Race.php`

**100.0%** of lines covered: 67 of 67.

[View on GitHub](https://github.com/psr-components/psr-components/blob/01e106bcd634cb750b5b3bd62604ba6210bdccf6/packages/http-client/src/Internal/Io/Race.php) at `01e106b`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | added | 100.0% | [#57 feat\(http-client\): Http3::Negotiate with Alt-Svc](https://github.com/psr-components/psr-components/pull/57) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Io;
      6
      7         use Closure;
      8         use Fiber;
      9         use LogicException;
     10         use Psr\Http\Message\UriInterface;
     11         use PsrComponents\Http\Client\Http2;
     12         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
     13         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     14         use PsrComponents\Http\Client\NetworkFailure;
     15         use PsrComponents\Http\Client\Tls;
     16
     17         /**
     18          * @internal
     19          */
     20         final class Race
     21         {
     22             public const float DELAY = 0.25;
     23
     24             private ?QuicConnection $quic = null;
     25
     26             private ?Task $quicAttempt = null;
     27
     28             private ?Task $tcpAttempt = null;
     29
     30             private bool $racing = false;
     31
     32             private bool $cancelled = false;
     33
     34             /** @var list<Connection> */
     35             private array $connections = [];
     36
     37             /**
     38              * @psalm-param Fiber $caller
     39              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $caller
     40              * @param Closure(): void $broken
     41              */
+    42    34x      private function __construct(private readonly Loop $loop, private readonly Fiber $caller, private readonly Closure $broken, private readonly Deadline $deadline) {}
     43
     44             /** @param Closure(): void $broken */
+    45    34x      public static function connect(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2, Closure $broken): Connection
     46             {
+    47    34x          $race = new self(Loop::running(), Fiber::getCurrent() ?? throw new LogicException('A race runs only inside Loop::run().'), $broken, $deadline);
+    48    34x          $kept = null;
     49
     50                 try {
+    51    34x              return $kept = $race->run($uri, $tls, $connectTimeout, $http2);
     52                 } finally {
+    53    34x              $race->release($kept);
     54                 }
     55             }
     56
+    57    34x      private function run(UriInterface $uri, Tls $tls, float $connectTimeout, Http2 $http2): Connection
     58             {
+    59    34x          $deadline = $this->deadline;
+    60    34x          $quic = $this->attempt(fn(): Connection => Connector::quic($uri, $tls, $connectTimeout, $deadline, $this->dialed(...)), $this->quicDone(...));
+    61    34x          $this->quicAttempt = $quic;
+    62    34x          $this->await(Deadline::in(self::DELAY), $quic);
     63
+    64    34x          if ($quic->done) {
+    65    20x              $outcome = self::outcome($quic);
     66
+    67    20x              if ($outcome instanceof Connection) {
+    68    13x                  return $outcome;
     69                     }
     70
+    71     7x              $this->blame();
     72
+    73     7x              return Connector::open($uri, $tls, $connectTimeout, $deadline, $http2);
     74                 }
     75
+    76    14x          $this->racing = true;
+    77    14x          $tcp = $this->attempt(static fn(): Connection => Connector::open($uri, $tls, $connectTimeout, $deadline, $http2), $this->tcpDone(...));
+    78    14x          $this->tcpAttempt = $tcp;
+    79    14x          $this->await(null, $quic, $tcp);
     80
+    81    11x          return $this->connections[0] ?? self::connection(self::outcome($tcp));
     82             }
     83
+    84    34x      private function dialed(QuicConnection $quic): void
     85             {
+    86    34x          $this->quic = $quic;
     87             }
     88
+    89    33x      private function quicDone(Connection|Failure $outcome): void
     90             {
+    91    33x          if ($outcome instanceof Connection) {
+    92    15x              $this->connections[] = $outcome;
     93                 }
     94
+    95    33x          if ($this->cancelled || !$this->racing || \count($this->connections) > 1) {
+    96    22x              return;
     97                 }
     98
+    99    11x          if ($outcome instanceof Connection) {
+   100     2x              $this->stop($this->tcpAttempt);
+   101     9x          } elseif ($this->connections === []) {
+   102     5x              $this->blame();
    103                 }
    104             }
    105
+   106    13x      private function tcpDone(Connection|Failure $outcome): void
    107             {
+   108    13x          if (!$outcome instanceof Connection) {
+   109     7x              return;
    110                 }
    111
+   112     6x          $this->connections[] = $outcome;
    113
+   114     6x          if ($this->cancelled || \count($this->connections) > 1 || $this->quicAttempt?->done !== false) {
+   115     1x              return;
    116                 }
    117
+   118     5x          if ($this->quic?->answered() !== true) {
+   119     4x              $this->blame();
    120                 }
    121
+   122     5x          $this->quic?->close(ErrorCode::NoError->value);
+   123     5x          $this->stop($this->quicAttempt);
    124             }
    125
+   126    16x      private function blame(): void
    127             {
+   128    16x          if ($this->quic?->answered() !== true || !$this->deadline->passed()) {
+   129    14x              ($this->broken)();
    130                 }
    131             }
    132
+   133    34x      private function release(?Connection $kept): void
    134             {
+   135    34x          $this->cancelled = true;
    136
+   137    34x          if ($this->quicAttempt?->done === false) {
+   138     3x              $this->quic?->close(ErrorCode::NoError->value);
+   139     3x              $this->stop($this->quicAttempt);
    140                 }
    141
+   142    34x          $this->stop($this->tcpAttempt);
    143
+   144    34x          foreach ($this->connections as $connection) {
+   145    21x              if ($connection !== $kept) {
+   146     1x                  $connection->close();
    147                     }
    148                 }
    149             }
    150
+   151    34x      private function stop(?Task $attempt): void
    152             {
+   153    34x          if (!$attempt instanceof Task || $attempt->done || !$attempt->fiber->isSuspended()) {
+   154    33x              return;
    155                 }
    156
+   157     7x          $this->loop->cancel($attempt->fiber);
+   158     7x          $attempt->fiber->throw(new Failure(NetworkFailure::Connect, 'the connection race for this origin ended before this attempt finished'));
    159             }
    160
    161             /**
    162              * @param Closure(): Connection $connect
    163              * @param Closure(Connection|Failure): void $done
    164              */
+   165    34x      private function attempt(Closure $connect, Closure $done): Task
    166             {
+   167    34x          return $this->loop->spawn(function () use ($connect, $done): Connection|Failure {
    168                     try {
+   169    34x                  $outcome = $connect();
+   170    21x              } catch (Failure $failure) {
+   171    20x                  $outcome = $failure;
    172                     }
    173
+   174    33x              $done($outcome);
+   175    33x              $this->loop->wake($this->caller);
    176
+   177    33x              return $outcome;
+   178    34x          });
    179             }
    180
+   181    34x      private function await(?Deadline $deadline, Task ...$tasks): void
    182             {
+   183    34x          foreach ($tasks as $task) {
+   184    34x              while (!$task->done) {
+   185    32x                  if (!$this->loop->park($deadline)) {
+   186    14x                      return;
    187                         }
    188                     }
    189                 }
    190             }
    191
+   192    24x      private static function outcome(Task $task): Connection|Failure
    193             {
    194                 /** @var Connection|Failure $outcome */
+   195    24x          $outcome = $task->result;
    196
+   197    24x          return $outcome;
    198             }
    199
+   200     4x      private static function connection(Connection|Failure $outcome): Connection
    201             {
+   202     4x          return $outcome instanceof Connection ? $outcome : throw $outcome;
    203             }
    204         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
