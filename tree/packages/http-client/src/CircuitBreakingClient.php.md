[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-client](../README.md) / [src](README.md) / `CircuitBreakingClient.php`

# `packages/http-client/src/CircuitBreakingClient.php`

**100.0%** of lines covered: 55 of 55.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/CircuitBreakingClient.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client;
      6
      7         use DateTimeImmutable;
      8         use Override;
      9         use Psr\Clock\ClockInterface;
     10         use Psr\EventDispatcher\EventDispatcherInterface;
     11         use Psr\Http\Client\ClientInterface;
     12         use Psr\Http\Client\NetworkExceptionInterface;
     13         use Psr\Http\Message\RequestInterface;
     14         use Psr\Http\Message\ResponseInterface;
     15         use Psr\Log\LoggerInterface;
     16         use PsrComponents\Clock\SystemClock;
     17         use PsrComponents\Http\Client\Exceptions\CircuitOpen;
     18         use PsrComponents\Http\Client\Exceptions\InvalidOption;
     19         use PsrComponents\Http\Client\Internal\Circuit;
     20         use PsrComponents\Http\Client\Internal\Io\Connector;
     21         use PsrComponents\Http\Client\Internal\Observer;
     22         use PsrComponents\Http\Client\Internal\Seconds;
     23
     24         final class CircuitBreakingClient implements ClientInterface
     25         {
     26             private readonly float $cooldown;
     27
     28             private readonly Observer $observer;
     29
     30             /** @var array<string, Circuit> */
     31             private array $circuits = [];
     32
+    33   156x      public function __construct(
     34                 private readonly ClientInterface $client,
     35                 private readonly int $threshold = 5,
     36                 float $cooldown = 30,
     37                 private readonly ClockInterface $clock = new SystemClock(),
     38                 ?EventDispatcherInterface $dispatcher = null,
     39                 ?LoggerInterface $logger = null,
     40             ) {
+    41   156x          if ($threshold < 1) {
+    42     1x              throw new InvalidOption('threshold', sprintf('must be 1 or more; got %d. Pass how many failures in a row open the circuit, such as 5', $threshold));
     43                 }
     44
+    45   155x          $this->cooldown = Seconds::positive('cooldown', $cooldown, '30');
+    46   153x          $this->observer = new Observer($dispatcher, $logger);
     47             }
     48
     49             #[Override]
+    50   153x      public function sendRequest(RequestInterface $request): ResponseInterface
     51             {
+    52   153x          $origin = Connector::origin($request->getUri());
+    53   153x          $circuit = $this->circuits[$origin] ??= new Circuit();
+    54   153x          $now = $this->clock->now();
     55
+    56   153x          if ($circuit->trial instanceof DateTimeImmutable) {
+    57     2x              throw new CircuitOpen($request, $origin, $circuit->trial, trial: true);
     58                 }
     59
+    60   153x          if ($circuit->until instanceof DateTimeImmutable && $now < $circuit->until) {
+    61     8x              throw new CircuitOpen($request, $origin, $circuit->until);
     62                 }
     63
+    64   153x          $trial = $circuit->until instanceof DateTimeImmutable;
     65
+    66   153x          if ($trial) {
+    67     7x              $circuit->trial = $now;
+    68     7x              ++$circuit->generation;
     69                 }
     70
+    71   153x          $generation = $circuit->generation;
+    72   153x          ++$circuit->inFlight;
     73
     74                 try {
+    75   153x              $response = $this->client->sendRequest($request);
+    76    16x          } catch (NetworkExceptionInterface $error) {
+    77    11x              $this->failed($origin, $circuit, $generation);
     78
+    79    11x              throw $error;
     80                 } finally {
+    81   153x              --$circuit->inFlight;
     82
+    83   153x              if ($trial && $circuit->generation === $generation) {
+    84     7x                  $circuit->trial = null;
     85                     }
     86
+    87   153x              $this->prune($origin, $circuit);
     88                 }
     89
+    90   143x          if (in_array($response->getStatusCode(), [502, 503, 504], true)) {
+    91    22x              $this->failed($origin, $circuit, $generation);
     92                 } else {
+    93   127x              $this->succeeded($origin, $circuit, $generation);
     94                 }
     95
+    96   143x          return $response;
     97             }
     98
+    99     6x      public function openUntil(RequestInterface $request): ?DateTimeImmutable
    100             {
+   101     6x          $circuit = $this->circuits[Connector::origin($request->getUri())] ?? null;
    102
+   103     6x          if ($circuit?->trial instanceof DateTimeImmutable) {
+   104     1x              return $circuit->trial;
    105                 }
    106
+   107     6x          $until = $circuit?->until;
    108
+   109     6x          return $until instanceof DateTimeImmutable && $this->clock->now() < $until ? $until : null;
    110             }
    111
+   112    32x      private function failed(string $origin, Circuit $circuit, int $generation): void
    113             {
+   114    32x          if ($generation !== $circuit->generation) {
+   115     1x              return;
    116                 }
    117
+   118    32x          $this->circuits[$origin] = $circuit;
+   119    32x          ++$circuit->failures;
    120
+   121    32x          if (!$circuit->until instanceof DateTimeImmutable && $circuit->failures < $this->threshold) {
+   122    16x              return;
    123                 }
    124
+   125    21x          $circuit->until = Seconds::after($this->clock->now(), $this->cooldown);
+   126    21x          $circuit->trial = null;
+   127    21x          ++$circuit->generation;
+   128    21x          $this->observer->opened($origin, $circuit->until);
    129             }
    130
+   131   127x      private function succeeded(string $origin, Circuit $circuit, int $generation): void
    132             {
+   133   127x          if ($generation !== $circuit->generation) {
+   134     1x              return;
    135                 }
    136
+   137   126x          $closed = $circuit->until instanceof DateTimeImmutable;
+   138   126x          $circuit->failures = 0;
+   139   126x          $circuit->until = null;
    140
+   141   126x          if ($closed) {
+   142     6x              ++$circuit->generation;
+   143     6x              $this->observer->closed($origin);
    144                 }
    145
+   146   126x          $this->prune($origin, $circuit);
    147             }
    148
+   149   153x      private function prune(string $origin, Circuit $circuit): void
    150             {
+   151   153x          if ($circuit->inFlight === 0 && $circuit->failures === 0 && !$circuit->until instanceof DateTimeImmutable && ($this->circuits[$origin] ?? null) === $circuit) {
+   152   144x              unset($this->circuits[$origin]);
    153                 }
    154             }
    155         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
