[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Batch.php`

# `packages/http-client/src/Internal/Batch.php`

**100.0%** of lines covered: 65 of 65.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Internal/Batch.php) at `4bbf6c8`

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
      5         namespace PsrComponents\Http\Client\Internal;
      6
      7         use Generator;
      8         use Psr\Http\Client\ClientExceptionInterface;
      9         use Psr\Http\Client\ClientInterface;
     10         use Psr\Http\Message\RequestInterface;
     11         use Psr\Http\Message\ResponseInterface;
     12         use PsrComponents\Async\Condition;
     13         use PsrComponents\Async\Exceptions\Cancelled;
     14         use PsrComponents\Async\Exceptions\ForeignSuspension;
     15         use PsrComponents\Async\Scope;
     16         use PsrComponents\Async\Task;
     17         use PsrComponents\Http\Client\Exceptions\InvalidOption;
     18         use PsrComponents\Http\Client\Responses;
     19         use Throwable;
     20
     21         /**
     22          * @internal
     23          */
     24         final class Batch
     25         {
     26             private const int PRODUCER_BUDGET = 1_000_000;
     27
     28             /** @var array<array-key, ResponseInterface> */
     29             private array $responses = [];
     30
     31             /** @var array<array-key, ClientExceptionInterface> */
     32             private array $failures = [];
     33
     34             /** @var array<array-key, true> */
     35             private array $keys = [];
     36
     37             private int $unfinished = 0;
     38
     39             private int $most = -1;
     40
     41             private bool $broken = false;
     42
     43             private int $producing = 0;
     44
     45             private readonly Condition $finished;
     46
+    47    95x      private function __construct(private readonly ClientInterface $client, private readonly int $limit)
     48             {
+    49    95x          $this->finished = new Condition();
     50             }
     51
     52             /** @param iterable<mixed, mixed> $requests */
+    53    97x      public static function send(ClientInterface $client, iterable $requests, int $limit): Responses
     54             {
+    55    97x          if ($limit < 1 || $limit > 512) {
+    56     2x              throw new InvalidOption('limit', sprintf('must be from 1 to 512; got %d. Pass how many requests may be in flight at once, such as 10', $limit));
     57                 }
     58
+    59    95x          return Runner::run(static fn(): Responses => new self($client, $limit)->drive($requests), 'requests', "is an iterable whose code suspends its Fiber outside psr-components/async, such as a generator that calls Fiber::suspend(), so Client::concurrently() can't pull from it. Make that code wait through psr-components/async (Task::sleep(), Io or a Condition), or pass the requests as an array");
     60             }
     61
+    62     3x      private static function refusal(string $client): InvalidOption
     63             {
+    64     3x          return new InvalidOption('client', sprintf("is %s, which suspends Fibers itself, so Client::concurrently() can't drive it. Send its requests with sendRequest() one at a time, or use its own concurrency API", $client));
     65             }
     66
     67             /** @param iterable<mixed, mixed> $requests */
+    68    95x      private function drive(iterable $requests): Responses
     69             {
     70                 try {
+    71    95x              $held = Scope::open(fn(Scope $scope): ?Throwable => $this->pull($scope, $requests));
+    72    19x          } catch (ForeignSuspension) {
+    73     3x              throw self::refusal(get_debug_type($this->client));
     74                 }
     75
+    76    77x          if ($held instanceof Throwable) {
+    77     5x              throw $held;
     78                 }
     79
+    80    72x          $responses = [];
+    81    72x          $failures = [];
     82
+    83    72x          foreach (array_keys($this->keys) as $key) {
+    84    71x              if (isset($this->responses[$key])) {
+    85    60x                  $responses[$key] = $this->responses[$key];
     86                     } else {
+    87    15x                  $failures[$key] = $this->failures[$key];
     88                     }
     89                 }
     90
+    91    72x          return new Responses($responses, $failures);
     92             }
     93
     94             /** @param iterable<mixed, mixed> $requests */
+    95    95x      private function pull(Scope $scope, iterable $requests): ?Throwable
     96             {
+    97    95x          $timed = !is_array($requests);
+    98    95x          $source = (static fn(): Generator => yield from $requests)();
+    99    95x          $held = null;
    100
    101                 try {
+   102    95x              $began = $timed ? hrtime(true) : 0;
    103
+   104    95x              for ($source->current(); $source->valid(); $source->next()) {
+   105    93x                  if ($timed) {
+   106    22x                      $this->producing += hrtime(true) - $began;
    107                         }
    108
+   109    93x                  $key = self::key($source->key());
+   110    93x                  $request = $source->current();
+   111    93x                  $this->check($key, $request);
+   112    93x                  $this->start($scope, $key, $request);
+   113    93x                  $this->await($this->limit - 1);
    114
+   115    93x                  if ($this->producing > self::PRODUCER_BUDGET && !$this->broken && $this->unfinished > 0) {
+   116     8x                      $this->producing = 0;
+   117     8x                      Task::pass();
    118                         }
    119
+   120    93x                  if ($this->broken) {
+   121     4x                      break;
    122                         }
    123
+   124    90x                  $began = $timed ? hrtime(true) : 0;
    125                     }
+   126    11x          } catch (Cancelled $cancelled) {
+   127     5x              throw $cancelled;
+   128     6x          } catch (Throwable $error) {
+   129     5x              $held = $error;
    130                 }
    131
+   132    90x          $this->await(0);
    133
+   134    85x          return $held;
    135             }
    136
+   137    94x      private function await(int $most): void
    138             {
+   139    94x          while ($this->unfinished > $most) {
+   140    66x              $this->most = $most;
+   141    66x              $this->finished->wait();
+   142    59x              $this->producing = 0;
    143                 }
    144             }
    145
+   146    93x      private static function key(mixed $key): int|string
    147             {
+   148    93x          return is_int($key) || is_string($key) ? $key : throw new InvalidOption('requests', sprintf('must use integer or string keys; got a %s key. Key each request by an integer or a string', get_debug_type($key)));
    149             }
    150
    151             /** @phpstan-assert RequestInterface $request */
+   152    93x      private function check(int|string $key, mixed $request): void
    153             {
+   154    93x          if (!$request instanceof RequestInterface) {
+   155     1x              throw new InvalidOption('requests', sprintf('must hold only requests; item %s is %s. Pass an iterable of RequestInterface objects', $key, get_debug_type($request)));
    156                 }
    157
+   158    93x          if (isset($this->keys[$key])) {
+   159     1x              throw new InvalidOption('requests', sprintf('has the key %s twice. Give each request its own key', $key));
    160                 }
    161
+   162    93x          $this->keys[$key] = true;
    163             }
    164
+   165    93x      private function start(Scope $scope, int|string $key, RequestInterface $request): void
    166             {
+   167    93x          ++$this->unfinished;
    168
    169                 try {
+   170    93x              $scope->spawn(function () use ($key, $request): void {
    171                         try {
+   172    93x                      $this->responses[$key] = $this->client->sendRequest($request);
+   173    32x                  } catch (ClientExceptionInterface $failure) {
+   174    17x                      $this->failures[$key] = $failure;
    175                         } finally {
+   176    93x                      if (!isset($this->responses[$key]) && !isset($this->failures[$key])) {
+   177    17x                          $this->broken = true;
    178                             }
    179
+   180    93x                      if (--$this->unfinished <= $this->most) {
+   181    65x                          $this->most = -1;
+   182    65x                          $this->finished->wake();
    183                             }
    184                         }
+   185    93x              }, eager: true);
+   186     2x          } catch (Throwable $refused) {
+   187     2x              --$this->unfinished;
    188
+   189     2x              throw $refused;
    190                 }
    191             }
    192         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
