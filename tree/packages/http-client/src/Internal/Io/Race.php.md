[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Race.php`

# `packages/http-client/src/Internal/Io/Race.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Io/Race.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
      8         use Psr\Http\Message\UriInterface;
      9         use PsrComponents\Async\Condition;
     10         use PsrComponents\Async\Net\TlsClient;
     11         use PsrComponents\Async\Scope;
     12         use PsrComponents\Async\Task;
     13         use PsrComponents\Dns\ResolverInterface;
     14         use PsrComponents\Http\Client\Http2;
     15         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     16         use PsrComponents\Http\Client\Tls;
     17
     18         /**
     19          * @internal
     20          */
     21         final class Race
     22         {
     23             public const float DELAY = 0.25;
     24
     25             private ?QuicConnection $quic = null;
     26
     27             /** @var Task<Connection|Failure>|null */
     28             private ?Task $quicAttempt = null;
     29
     30             /** @var Task<Connection|Failure>|null */
     31             private ?Task $tcpAttempt = null;
     32
     33             private bool $racing = false;
     34
     35             private bool $cancelled = false;
     36
     37             /** @var list<Connection> */
     38             private array $connections = [];
     39
     40             private readonly Condition $settled;
     41
     42             /** @param Closure(): void $broken */
+    43    44x      private function __construct(private readonly Closure $broken, private readonly Deadline $deadline)
     44             {
+    45    44x          $this->settled = new Condition();
     46             }
     47
     48             /** @param Closure(): void $broken */
+    49    46x      public static function connect(UriInterface $uri, Tls $tls, ResolverInterface $resolver, float $connectTimeout, Deadline $deadline, Http2 $http2, Closure $broken): Connection
     50             {
+    51    46x          $dial = Dial::to($uri, $connectTimeout, $deadline);
+    52    46x          $client = $dial->client($tls, Connector::alpn($http2));
+    53    46x          $addresses = $dial->addresses($resolver);
+    54    44x          $race = new self($broken, $deadline);
+    55    44x          $kept = null;
     56
     57                 try {
+    58    44x              return $kept = Scope::open(static fn(Scope $scope): Connection => $race->within($scope, $uri, $dial, $addresses, $client, $tls, $http2));
     59                 } finally {
+    60    44x              $race->release($kept);
     61                 }
     62             }
     63
     64             /** @param non-empty-list<string> $addresses */
+    65    44x      private function within(Scope $scope, UriInterface $uri, Dial $dial, array $addresses, ?TlsClient $client, Tls $tls, Http2 $http2): Connection
     66             {
+    67    44x          $overTcp = static fn(): Connection => Connector::opened($uri, $dial->connect($addresses, $client), $http2);
     68
     69                 try {
+    70    44x              $quic = $this->spawn($scope, fn(): Connection => Connector::handshake($uri, $dial, $addresses[0], $tls, $this->dialed(...)), $this->quicDone(...));
+    71    44x              $this->quicAttempt = $quic;
+    72    44x              $this->settled->wait(min(self::DELAY, $this->deadline->remaining()));
     73
+    74    44x              if ($quic->done) {
+    75    23x                  $outcome = $quic->await();
     76
+    77    23x                  if ($outcome instanceof Connection) {
+    78    13x                      return $outcome;
     79                         }
     80
+    81    10x                  $this->blame();
     82
+    83    10x                  return $overTcp();
     84                     }
     85
+    86    21x              $this->racing = true;
+    87    21x              $tcp = $this->spawn($scope, $overTcp, $this->tcpDone(...));
+    88    21x              $this->tcpAttempt = $tcp;
     89
+    90    21x              while ($this->connections === [] && !array_all([$quic, $tcp], static fn(Task $attempt): bool => $attempt->done)) {
+    91    21x                  $this->settled->wait();
     92                     }
     93
+    94    17x              return $this->connections[0] ?? self::connection($tcp->await());
     95                 } finally {
+    96    44x              $this->cancelled = true;
+    97    44x              $scope->cancel();
     98                 }
     99             }
    100
+   101    41x      private function dialed(QuicConnection $quic): void
    102             {
+   103    41x          $this->quic = $quic;
    104             }
    105
+   106    32x      private function quicDone(Connection|Failure $outcome): void
    107             {
+   108    32x          if ($outcome instanceof Connection) {
+   109    15x              $this->connections[] = $outcome;
    110                 }
    111
+   112    32x          if ($this->cancelled || !$this->racing || \count($this->connections) > 1) {
+   113    23x              return;
    114                 }
    115
+   116     9x          if ($outcome instanceof Connection) {
+   117     2x              $this->tcpAttempt?->cancel();
+   118     7x          } elseif ($this->connections === []) {
+   119     7x              $this->blame();
    120                 }
    121             }
    122
+   123    18x      private function tcpDone(Connection|Failure $outcome): void
    124             {
+   125    18x          if (!$outcome instanceof Connection) {
+   126     7x              return;
    127                 }
    128
+   129    11x          $this->connections[] = $outcome;
    130
+   131    11x          if ($this->cancelled || \count($this->connections) > 1 || $this->quicAttempt?->done !== false) {
+   132     1x              return;
    133                 }
    134
+   135    10x          if ($this->quic?->answered() !== true) {
+   136     9x              $this->blame();
    137                 }
    138
+   139     9x          $this->quicAttempt->cancel();
    140             }
    141
+   142    26x      private function blame(): void
    143             {
+   144    26x          if ($this->quic instanceof QuicConnection && (!$this->quic->answered() || !$this->deadline->passed())) {
+   145    21x              ($this->broken)();
    146                 }
    147             }
    148
+   149    44x      private function release(?Connection $kept): void
    150             {
+   151    44x          foreach ($this->connections as $connection) {
+   152    26x              if ($connection !== $kept) {
+   153     3x                  $connection->close();
    154                     }
    155                 }
    156             }
    157
    158             /**
    159              * @param Closure(): Connection $connect
    160              * @param Closure(Connection|Failure): void $done
    161              * @return Task<Connection|Failure>
    162              */
+   163    44x      private function spawn(Scope $scope, Closure $connect, Closure $done): Task
    164             {
+   165    44x          return $scope->spawn(function () use ($connect, $done): Connection|Failure {
    166                     try {
    167                         try {
+   168    44x                      $outcome = $connect();
+   169    31x                  } catch (Failure $failure) {
+   170    18x                      $outcome = $failure;
    171                         }
    172
+   173    42x                  $done($outcome);
    174
+   175    41x                  return $outcome;
    176                     } finally {
+   177    44x                  $this->settled->wake();
    178                     }
+   179    44x          });
    180             }
    181
+   182     6x      private static function connection(Connection|Failure $outcome): Connection
    183             {
+   184     6x          return $outcome instanceof Connection ? $outcome : throw $outcome;
    185             }
    186         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
