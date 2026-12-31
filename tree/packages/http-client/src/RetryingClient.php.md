[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-client](../README.md) / [src](README.md) / `RetryingClient.php`

# `packages/http-client/src/RetryingClient.php`

**100.0%** of lines covered: 52 of 52.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/RetryingClient.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |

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
     17         use PsrComponents\Async\Exceptions\Cancelled;
     18         use PsrComponents\Clock\SystemClock;
     19         use PsrComponents\Http\Client\Exceptions\CircuitOpen;
     20         use PsrComponents\Http\Client\Exceptions\InvalidOption;
     21         use PsrComponents\Http\Client\Exceptions\NetworkError;
     22         use PsrComponents\Http\Client\Internal\Observer;
     23         use PsrComponents\Http\Client\Internal\RetryAfter;
     24         use PsrComponents\Http\Client\Internal\Safety;
     25         use PsrComponents\Http\Client\Internal\Seconds;
     26         use PsrComponents\Http\Client\Internal\Wait;
     27         use Random\IntervalBoundary;
     28         use Random\Randomizer;
     29         use Throwable;
     30
     31         final readonly class RetryingClient implements ClientInterface
     32         {
     33             private float $baseDelay;
     34
     35             private float $maxDelay;
     36
     37             private float $maxElapsed;
     38
     39             private Observer $observer;
     40
+    41   235x      public function __construct(
     42                 private ClientInterface $client,
     43                 private int $retries = 3,
     44                 float $baseDelay = 0.5,
     45                 float $maxDelay = 30,
     46                 float $maxElapsed = 60,
     47                 private ClockInterface $clock = new SystemClock(),
     48                 ?EventDispatcherInterface $dispatcher = null,
     49                 ?LoggerInterface $logger = null,
     50                 private Randomizer $randomizer = new Randomizer(),
     51             ) {
+    52   235x          if ($retries < 0) {
+    53     1x              throw new InvalidOption('retries', sprintf('must be 0 or more; got %d. Pass 0 to send each request once', $retries));
     54                 }
     55
+    56   234x          $this->baseDelay = Seconds::positive('baseDelay', $baseDelay, '0.5');
+    57   232x          $this->maxDelay = Seconds::positive('maxDelay', $maxDelay, '30');
     58
+    59   231x          if ($maxDelay < $baseDelay) {
+    60     1x              throw new InvalidOption('maxDelay', sprintf('must be at least baseDelay, %s; got %s. Pass a number of seconds, such as 30', $baseDelay, $maxDelay));
     61                 }
     62
+    63   230x          $this->maxElapsed = Seconds::positive('maxElapsed', $maxElapsed, '60');
+    64   228x          $this->observer = new Observer($dispatcher, $logger);
     65             }
     66
     67             #[Override]
+    68   228x      public function sendRequest(RequestInterface $request): ResponseInterface
     69             {
+    70   228x          $elapsed = 0.0;
+    71   228x          $last = null;
     72
+    73   228x          for ($attempt = 1; ; ++$attempt) {
+    74   228x              $started = hrtime(true);
     75
     76                     try {
+    77   228x                  $outcome = $this->client->sendRequest($request);
+    78    31x              } catch (CircuitOpen $open) {
+    79     4x                  if ($last === null) {
+    80     2x                      throw $open;
     81                         }
     82
+    83     2x                  return self::settle($last);
+    84    28x              } catch (ClientExceptionInterface $error) {
+    85    27x                  $outcome = $error;
     86                     }
     87
+    88   227x              $elapsed += floor((float) (hrtime(true) - $started) / 1_000_000.0) / 1_000.0;
+    89   227x              $delay = $attempt <= $this->retries ? $this->delay($request, $outcome, $attempt) : null;
     90
+    91   227x              if ($delay === null || $elapsed + $delay > $this->maxElapsed || $this->refused($request, $delay) || !self::rewound($request)) {
+    92   223x                  return self::settle($outcome);
     93                     }
     94
+    95    31x              $this->observer->retrying($request, $attempt + 1, $delay, $outcome);
+    96    31x              Wait::for($this->clock, $delay);
+    97    31x              $elapsed += $delay;
+    98    31x              $last = $outcome;
     99                 }
    100             }
    101
+   102    34x      private function refused(RequestInterface $request, float $delay): bool
    103             {
+   104    34x          $until = $this->client instanceof CircuitBreakingClient ? $this->client->openUntil($request) : null;
    105
+   106    34x          return $until instanceof DateTimeImmutable && $until > Seconds::after($this->clock->now(), $delay);
    107             }
    108
+   109    54x      private function delay(RequestInterface $request, ResponseInterface|ClientExceptionInterface $outcome, int $attempt): ?float
    110             {
+   111    54x          if (!$this->retryable($request, $outcome) || !Safety::resendable($request)) {
+   112    40x              return null;
    113                 }
    114
+   115    35x          $asked = $outcome instanceof ResponseInterface ? RetryAfter::seconds($outcome, $this->clock) : null;
    116
+   117    35x          if ($asked !== null) {
+   118     7x              return $asked <= $this->maxDelay ? $asked : null;
    119                 }
    120
+   121    28x          return $this->randomizer->getFloat(0.0, min($this->maxDelay, $this->baseDelay * 2.0 ** ($attempt - 1)), IntervalBoundary::ClosedClosed);
    122             }
    123
+   124    54x      private function retryable(RequestInterface $request, ResponseInterface|ClientExceptionInterface $outcome): bool
    125             {
+   126    54x          if ($outcome instanceof ResponseInterface) {
+   127    47x              $status = $outcome->getStatusCode();
    128
+   129    47x              return $status === 429 || (in_array($status, [502, 503, 504], true) && Safety::repeatable($request));
    130                 }
    131
+   132    15x          if (!$outcome instanceof NetworkExceptionInterface) {
+   133     2x              return false;
    134                 }
    135
+   136    13x          return ($outcome instanceof NetworkError && !$outcome->sent) || Safety::repeatable($request);
    137             }
    138
+   139    33x      private static function rewound(RequestInterface $request): bool
    140             {
+   141    33x          $body = $request->getBody();
    142
    143                 try {
+   144    33x              if ($body->isSeekable()) {
+   145    33x                  $body->rewind();
    146                     }
+   147     2x          } catch (Cancelled $cancelled) {
+   148     1x              throw $cancelled;
+   149     1x          } catch (Throwable) {
+   150     1x              return false;
    151                 }
    152
+   153    31x          return true;
    154             }
    155
+   156   225x      private static function settle(ResponseInterface|ClientExceptionInterface $outcome): ResponseInterface
    157             {
+   158   225x          if ($outcome instanceof ClientExceptionInterface) {
+   159    21x              throw $outcome;
    160                 }
    161
+   162   206x          return $outcome;
    163             }
    164         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
