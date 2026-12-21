[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-client](../README.md) / [src](README.md) / `RetryingClient.php`

# `packages/http-client/src/RetryingClient.php`

**100.0%** of lines covered: 50 of 50.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/RetryingClient.php) at `dafbbc2`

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
     11         use Psr\Http\Client\ClientExceptionInterface;
     12         use Psr\Http\Client\ClientInterface;
     13         use Psr\Http\Client\NetworkExceptionInterface;
     14         use Psr\Http\Message\RequestInterface;
     15         use Psr\Http\Message\ResponseInterface;
     16         use Psr\Log\LoggerInterface;
     17         use PsrComponents\Clock\SystemClock;
     18         use PsrComponents\Http\Client\Exceptions\CircuitOpen;
     19         use PsrComponents\Http\Client\Exceptions\InvalidOption;
     20         use PsrComponents\Http\Client\Exceptions\NetworkError;
     21         use PsrComponents\Http\Client\Internal\Observer;
     22         use PsrComponents\Http\Client\Internal\RetryAfter;
     23         use PsrComponents\Http\Client\Internal\Safety;
     24         use PsrComponents\Http\Client\Internal\Seconds;
     25         use PsrComponents\Http\Client\Internal\Wait;
     26         use Random\IntervalBoundary;
     27         use Random\Randomizer;
     28         use Throwable;
     29
     30         final readonly class RetryingClient implements ClientInterface
     31         {
     32             private float $baseDelay;
     33
     34             private float $maxDelay;
     35
     36             private float $maxElapsed;
     37
     38             private Observer $observer;
     39
+    40   188x      public function __construct(
     41                 private ClientInterface $client,
     42                 private int $retries = 3,
     43                 float $baseDelay = 0.5,
     44                 float $maxDelay = 30,
     45                 float $maxElapsed = 60,
     46                 private ClockInterface $clock = new SystemClock(),
     47                 ?EventDispatcherInterface $dispatcher = null,
     48                 ?LoggerInterface $logger = null,
     49                 private Randomizer $randomizer = new Randomizer(),
     50             ) {
+    51   188x          if ($retries < 0) {
+    52     1x              throw new InvalidOption('retries', sprintf('must be 0 or more; got %d. Pass 0 to send each request once', $retries));
     53                 }
     54
+    55   187x          $this->baseDelay = Seconds::positive('baseDelay', $baseDelay, '0.5');
+    56   185x          $this->maxDelay = Seconds::positive('maxDelay', $maxDelay, '30');
     57
+    58   184x          if ($maxDelay < $baseDelay) {
+    59     1x              throw new InvalidOption('maxDelay', sprintf('must be at least baseDelay, %s; got %s. Pass a number of seconds, such as 30', $baseDelay, $maxDelay));
     60                 }
     61
+    62   183x          $this->maxElapsed = Seconds::positive('maxElapsed', $maxElapsed, '60');
+    63   181x          $this->observer = new Observer($dispatcher, $logger);
     64             }
     65
     66             #[Override]
+    67   181x      public function sendRequest(RequestInterface $request): ResponseInterface
     68             {
+    69   181x          $elapsed = 0.0;
+    70   181x          $last = null;
     71
+    72   181x          for ($attempt = 1; ; ++$attempt) {
+    73   181x              $started = hrtime(true);
     74
     75                     try {
+    76   181x                  $outcome = $this->client->sendRequest($request);
+    77    25x              } catch (CircuitOpen $open) {
+    78     4x                  if ($last === null) {
+    79     2x                      throw $open;
     80                         }
     81
+    82     2x                  return self::settle($last);
+    83    22x              } catch (ClientExceptionInterface $error) {
+    84    21x                  $outcome = $error;
     85                     }
     86
+    87   180x              $elapsed += floor((float) (hrtime(true) - $started) / 1_000_000.0) / 1_000.0;
+    88   180x              $delay = $attempt <= $this->retries ? $this->delay($request, $outcome, $attempt) : null;
     89
+    90   180x              if ($delay === null || $elapsed + $delay > $this->maxElapsed || $this->refused($request, $delay) || !self::rewound($request)) {
+    91   177x                  return self::settle($outcome);
     92                     }
     93
+    94    31x              $this->observer->retrying($request, $attempt + 1, $delay, $outcome);
+    95    31x              Wait::for($this->clock, $delay);
+    96    31x              $elapsed += $delay;
+    97    31x              $last = $outcome;
     98                 }
     99             }
    100
+   101    33x      private function refused(RequestInterface $request, float $delay): bool
    102             {
+   103    33x          $until = $this->client instanceof CircuitBreakingClient ? $this->client->openUntil($request) : null;
    104
+   105    33x          return $until instanceof DateTimeImmutable && $until > Seconds::after($this->clock->now(), $delay);
    106             }
    107
+   108    50x      private function delay(RequestInterface $request, ResponseInterface|ClientExceptionInterface $outcome, int $attempt): ?float
    109             {
+   110    50x          if (!$this->retryable($request, $outcome) || !Safety::resendable($request)) {
+   111    37x              return null;
    112                 }
    113
+   114    34x          $asked = $outcome instanceof ResponseInterface ? RetryAfter::seconds($outcome, $this->clock) : null;
    115
+   116    34x          if ($asked !== null) {
+   117     7x              return $asked <= $this->maxDelay ? $asked : null;
    118                 }
    119
+   120    27x          return $this->randomizer->getFloat(0.0, min($this->maxDelay, $this->baseDelay * 2.0 ** ($attempt - 1)), IntervalBoundary::ClosedClosed);
    121             }
    122
+   123    50x      private function retryable(RequestInterface $request, ResponseInterface|ClientExceptionInterface $outcome): bool
    124             {
+   125    50x          if ($outcome instanceof ResponseInterface) {
+   126    46x              $status = $outcome->getStatusCode();
    127
+   128    46x              return $status === 429 || (in_array($status, [502, 503, 504], true) && Safety::repeatable($request));
    129                 }
    130
+   131    12x          if (!$outcome instanceof NetworkExceptionInterface) {
+   132     2x              return false;
    133                 }
    134
+   135    10x          return ($outcome instanceof NetworkError && !$outcome->sent) || Safety::repeatable($request);
    136             }
    137
+   138    32x      private static function rewound(RequestInterface $request): bool
    139             {
+   140    32x          $body = $request->getBody();
    141
    142                 try {
+   143    32x              if ($body->isSeekable()) {
+   144    32x                  $body->rewind();
    145                     }
+   146     1x          } catch (Throwable) {
+   147     1x              return false;
    148                 }
    149
+   150    31x          return true;
    151             }
    152
+   153   179x      private static function settle(ResponseInterface|ClientExceptionInterface $outcome): ResponseInterface
    154             {
+   155   179x          if ($outcome instanceof ClientExceptionInterface) {
+   156    15x              throw $outcome;
    157                 }
    158
+   159   166x          return $outcome;
    160             }
    161         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
