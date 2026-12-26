[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Batch.php`

# `packages/http-client/src/Internal/Batch.php`

**100.0%** of lines covered: 79 of 79.

[View on GitHub](https://github.com/psr-components/psr-components/blob/3256b075d94a8ae6dbde304cbec6d291be940827/packages/http-client/src/Internal/Batch.php) at `3256b07`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal;
      6
      7         use Fiber;
      8         use Generator;
      9         use LogicException;
     10         use Psr\Http\Client\ClientExceptionInterface;
     11         use Psr\Http\Client\ClientInterface;
     12         use Psr\Http\Message\RequestInterface;
     13         use Psr\Http\Message\ResponseInterface;
     14         use PsrComponents\Http\Client\Exceptions\InvalidOption;
     15         use PsrComponents\Http\Client\Internal\Io\ForeignSuspension;
     16         use PsrComponents\Http\Client\Internal\Io\Loop;
     17         use PsrComponents\Http\Client\Responses;
     18         use Throwable;
     19         use WeakMap;
     20
     21         /**
     22          * @internal
     23          */
     24         final class Batch
     25         {
     26             /** @var array<array-key, ResponseInterface> */
     27             private array $responses = [];
     28
     29             /** @var array<array-key, ClientExceptionInterface> */
     30             private array $failures = [];
     31
     32             /** @var array<array-key, true> */
     33             private array $keys = [];
     34
     35             /**
     36              * @var array<int, Fiber>
     37              * @psalm-var array<int, Fiber>
     38              * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
     39              */
     40             private array $inFlight = [];
     41
     42             private ?Throwable $stop = null;
     43
     44             /**
     45              * @psalm-var WeakMap<Fiber, string>|null
     46              * @phpstan-var WeakMap<Fiber<mixed, mixed, mixed, mixed>, string>|null
     47              */
     48             private static ?WeakMap $clients = null;
     49
+    50    68x      private function __construct(private readonly ClientInterface $client, private readonly Loop $loop, private readonly int $limit) {}
     51
     52             /** @param iterable<mixed, mixed> $requests */
+    53    70x      public static function send(ClientInterface $client, iterable $requests, int $limit): Responses
     54             {
+    55    70x          if ($limit < 1 || $limit > 512) {
+    56     2x              throw new InvalidOption('limit', sprintf('must be from 1 to 512; got %d. Pass how many requests may be in flight at once, such as 10', $limit));
     57                 }
     58
     59                 try {
+    60    68x              $active = Loop::active();
     61
+    62    68x              if ($active instanceof Loop && Fiber::getCurrent() instanceof Fiber) {
+    63     7x                  return new self($client, $active, $limit)->drive($requests);
     64                     }
     65
+    66    67x              $loop = new Loop();
     67
+    68    67x              return $loop->run(static fn(): Responses => new self($client, $loop, $limit)->drive($requests));
+    69    14x          } catch (ForeignSuspension $suspension) {
+    70     2x              throw self::refusal($suspension);
     71                 }
     72             }
     73
+    74     4x      public static function refusal(ForeignSuspension $suspension): InvalidOption
     75             {
+    76     4x          $client = self::clients()[$suspension->fiber] ?? 'a client';
     77
+    78     4x          return new InvalidOption('client', sprintf("is %s, which suspends Fibers itself, so Client::concurrently() can't drive it. Send its requests with sendRequest() one at a time, or use its own concurrency API", $client));
     79             }
     80
     81             /**
     82              * @psalm-return WeakMap<Fiber, string>
     83              * @phpstan-return WeakMap<Fiber<mixed, mixed, mixed, mixed>, string>
     84              */
+    85    67x      private static function clients(): WeakMap
     86             {
+    87    67x          return self::$clients ??= new WeakMap();
     88             }
     89
     90             /** @param iterable<mixed, mixed> $requests */
+    91    68x      private function drive(iterable $requests): Responses
     92             {
+    93    68x          $controller = Fiber::getCurrent() ?? throw new LogicException('A batch runs only inside Loop::run().');
+    94    68x          $pending = null;
     95
+    96    68x          $source = (static fn(): Generator => yield from $requests)();
+    97    68x          $started = false;
     98
     99                 try {
+   100    68x              while (true) {
+   101    68x                  while (count($this->inFlight) >= $this->limit && !$this->stop instanceof Throwable) {
+   102    10x                      $this->await();
    103                         }
    104
+   105    68x                  if ($this->stop instanceof Throwable) {
+   106     1x                      break;
    107                         }
    108
+   109    68x                  $started ? $source->next() : $started = true;
    110
+   111    68x                  if (!$source->valid()) {
+   112    63x                      break;
    113                         }
    114
+   115    67x                  $key = self::key($source->key());
+   116    67x                  $request = $source->current();
+   117    67x                  $this->check($key, $request);
+   118    67x                  $this->start($controller, $key, $request);
    119                     }
+   120     5x          } catch (Abandoned $abandoned) {
+   121     1x              $this->stop ??= $abandoned;
+   122     4x          } catch (Throwable $error) {
+   123     4x              $pending = $error;
    124                 }
    125
+   126    68x          while ($this->inFlight !== [] && !$this->stop instanceof Throwable) {
+   127    42x              $this->await();
    128                 }
    129
+   130    68x          $stop = $this->stop;
    131
+   132    68x          if ($stop instanceof Throwable) {
+   133    10x              $this->abandon();
    134
+   135    10x              throw $stop;
    136                 }
    137
+   138    59x          if ($pending instanceof Throwable) {
+   139     4x              throw $pending;
    140                 }
    141
+   142    55x          $responses = [];
+   143    55x          $failures = [];
    144
+   145    55x          foreach (array_keys($this->keys) as $key) {
+   146    54x              if (isset($this->responses[$key])) {
+   147    43x                  $responses[$key] = $this->responses[$key];
    148                     } else {
+   149    14x                  $failures[$key] = $this->failures[$key];
    150                     }
    151                 }
    152
+   153    55x          return new Responses($responses, $failures);
    154             }
    155
+   156    67x      private static function key(mixed $key): int|string
    157             {
+   158    67x          return is_int($key) || is_string($key) ? $key : throw new InvalidOption('requests', sprintf('must use integer or string keys; got a %s key. Key each request by an integer or a string', get_debug_type($key)));
    159             }
    160
    161             /** @phpstan-assert RequestInterface $request */
+   162    67x      private function check(int|string $key, mixed $request): void
    163             {
+   164    67x          if (!$request instanceof RequestInterface) {
+   165     1x              throw new InvalidOption('requests', sprintf('must hold only requests; item %s is %s. Pass an iterable of RequestInterface objects', $key, get_debug_type($request)));
    166                 }
    167
+   168    67x          if (isset($this->keys[$key])) {
+   169     1x              throw new InvalidOption('requests', sprintf('has the key %s twice. Give each request its own key', $key));
    170                 }
    171
+   172    67x          $this->keys[$key] = true;
    173             }
    174
    175             /**
    176              * @psalm-param Fiber $controller
    177              * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $controller
    178              */
+   179    67x      private function start(Fiber $controller, int|string $key, RequestInterface $request): void
    180             {
+   181    67x          $spawned = $this->loop->spawn(function () use ($controller, $key, $request): void {
+   182    67x              $self = Fiber::getCurrent();
    183
+   184    67x              if ($self instanceof Fiber) {
+   185    67x                  self::clients()->offsetSet($self, get_debug_type($this->client));
    186                     }
    187
    188                     try {
+   189    67x                  $this->responses[$key] = $this->client->sendRequest($request);
+   190    24x              } catch (ClientExceptionInterface $failure) {
+   191    16x                  $this->failures[$key] = $failure;
+   192    10x              } catch (Throwable $error) {
+   193    10x                  $this->stop ??= $error;
    194                     } finally {
+   195    66x                  $self = Fiber::getCurrent();
    196
+   197    66x                  if ($self instanceof Fiber) {
+   198    66x                      unset($this->inFlight[spl_object_id($self)], self::clients()[$self]);
    199                         }
    200
+   201    66x                  $this->loop->wake($controller);
    202                     }
+   203    67x          });
    204
+   205    66x          if (!$spawned->done) {
+   206    48x              $this->inFlight[spl_object_id($spawned->fiber)] = $spawned->fiber;
    207                 }
    208             }
    209
+   210    48x      private function await(): void
    211             {
    212                 try {
+   213    48x              $this->loop->park();
+   214     3x          } catch (Abandoned $abandoned) {
+   215     3x              $this->stop ??= $abandoned;
    216                 }
    217             }
    218
+   219    10x      private function abandon(): void
    220             {
+   221    10x          foreach ($this->inFlight as $fiber) {
+   222     7x              $this->loop->cancel($fiber);
    223
+   224     7x              $fiber->throw(new Abandoned('The batch stopped.'));
    225
+   226     7x              if (!$fiber->isTerminated()) {
+   227     7x                  $this->loop->cancel($fiber);
    228                     }
    229                 }
    230
+   231    10x          $this->inFlight = [];
    232             }
    233         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
