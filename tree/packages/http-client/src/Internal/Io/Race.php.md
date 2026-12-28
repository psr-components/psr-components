[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Race.php`

# `packages/http-client/src/Internal/Io/Race.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Internal/Io/Race.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     10         use PsrComponents\Async\Scope;
     11         use PsrComponents\Async\Task;
     12         use PsrComponents\Http\Client\Http2;
     13         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     14         use PsrComponents\Http\Client\Tls;
     15
     16         /**
     17          * @internal
     18          */
     19         final class Race
     20         {
     21             public const float DELAY = 0.25;
     22
     23             private ?QuicConnection $quic = null;
     24
     25             /** @var Task<Connection|Failure>|null */
     26             private ?Task $quicAttempt = null;
     27
     28             /** @var Task<Connection|Failure>|null */
     29             private ?Task $tcpAttempt = null;
     30
     31             private bool $racing = false;
     32
     33             private bool $cancelled = false;
     34
     35             /** @var list<Connection> */
     36             private array $connections = [];
     37
     38             private readonly Condition $settled;
     39
     40             /** @param Closure(): void $broken */
+    41    38x      private function __construct(private readonly Closure $broken, private readonly Deadline $deadline)
     42             {
+    43    38x          $this->settled = new Condition();
     44             }
     45
     46             /** @param Closure(): void $broken */
+    47    38x      public static function connect(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2, Closure $broken): Connection
     48             {
+    49    38x          $race = new self($broken, $deadline);
+    50    38x          $kept = null;
     51
     52                 try {
+    53    38x              return $kept = Scope::open(static fn(Scope $scope): Connection => $race->within($scope, $uri, $tls, $connectTimeout, $http2));
     54                 } finally {
+    55    38x              $race->release($kept);
     56                 }
     57             }
     58
+    59    38x      private function within(Scope $scope, UriInterface $uri, Tls $tls, float $connectTimeout, Http2 $http2): Connection
     60             {
+    61    38x          $deadline = $this->deadline;
     62
     63                 try {
+    64    38x              $quic = $this->spawn($scope, fn(): Connection => Connector::quic($uri, $tls, $connectTimeout, $deadline, $this->dialed(...)), $this->quicDone(...));
+    65    38x              $this->quicAttempt = $quic;
+    66    38x              $this->settled->wait(min(self::DELAY, $deadline->remaining()));
     67
+    68    38x              if ($quic->done) {
+    69    19x                  $outcome = $quic->await();
     70
+    71    19x                  if ($outcome instanceof Connection) {
+    72    13x                      return $outcome;
     73                         }
     74
+    75     6x                  $this->blame();
     76
+    77     6x                  return Connector::open($uri, $tls, $connectTimeout, $deadline, $http2);
     78                     }
     79
+    80    19x              $this->racing = true;
+    81    19x              $tcp = $this->spawn($scope, static fn(): Connection => Connector::open($uri, $tls, $connectTimeout, $deadline, $http2), $this->tcpDone(...));
+    82    19x              $this->tcpAttempt = $tcp;
     83
+    84    19x              while ($this->connections === [] && !array_all([$quic, $tcp], static fn(Task $attempt): bool => $attempt->done)) {
+    85    19x                  $this->settled->wait();
     86                     }
     87
+    88    15x              return $this->connections[0] ?? self::connection($tcp->await());
     89                 } finally {
+    90    38x              $this->cancelled = true;
+    91    38x              $scope->cancel();
     92                 }
     93             }
     94
+    95    38x      private function dialed(QuicConnection $quic): void
     96             {
+    97    38x          $this->quic = $quic;
     98             }
     99
+   100    28x      private function quicDone(Connection|Failure $outcome): void
    101             {
+   102    28x          if ($outcome instanceof Connection) {
+   103    15x              $this->connections[] = $outcome;
    104                 }
    105
+   106    28x          if ($this->cancelled || !$this->racing || \count($this->connections) > 1) {
+   107    19x              return;
    108                 }
    109
+   110     9x          if ($outcome instanceof Connection) {
+   111     2x              $this->tcpAttempt?->cancel();
+   112     7x          } elseif ($this->connections === []) {
+   113     7x              $this->blame();
    114                 }
    115             }
    116
+   117    16x      private function tcpDone(Connection|Failure $outcome): void
    118             {
+   119    16x          if (!$outcome instanceof Connection) {
+   120     7x              return;
    121                 }
    122
+   123     9x          $this->connections[] = $outcome;
    124
+   125     9x          if ($this->cancelled || \count($this->connections) > 1 || $this->quicAttempt?->done !== false) {
+   126     1x              return;
    127                 }
    128
+   129     8x          if ($this->quic?->answered() !== true) {
+   130     7x              $this->blame();
    131                 }
    132
+   133     7x          $this->quicAttempt->cancel();
    134             }
    135
+   136    20x      private function blame(): void
    137             {
+   138    20x          if ($this->quic?->answered() !== true || !$this->deadline->passed()) {
+   139    18x              ($this->broken)();
    140                 }
    141             }
    142
+   143    38x      private function release(?Connection $kept): void
    144             {
+   145    38x          foreach ($this->connections as $connection) {
+   146    24x              if ($connection !== $kept) {
+   147     3x                  $connection->close();
    148                     }
    149                 }
    150             }
    151
    152             /**
    153              * @param Closure(): Connection $connect
    154              * @param Closure(Connection|Failure): void $done
    155              * @return Task<Connection|Failure>
    156              */
+   157    38x      private function spawn(Scope $scope, Closure $connect, Closure $done): Task
    158             {
+   159    38x          return $scope->spawn(function () use ($connect, $done): Connection|Failure {
    160                     try {
    161                         try {
+   162    38x                      $outcome = $connect();
+   163    25x                  } catch (Failure $failure) {
+   164    14x                      $outcome = $failure;
    165                         }
    166
+   167    36x                  $done($outcome);
    168
+   169    35x                  return $outcome;
    170                     } finally {
+   171    38x                  $this->settled->wake();
    172                     }
+   173    38x          });
    174             }
    175
+   176     6x      private static function connection(Connection|Failure $outcome): Connection
    177             {
+   178     6x          return $outcome instanceof Connection ? $outcome : throw $outcome;
    179             }
    180         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
