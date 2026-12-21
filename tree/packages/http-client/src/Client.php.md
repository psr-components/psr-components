[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-client](../README.md) / [src](README.md) / `Client.php`

# `packages/http-client/src/Client.php`

**100.0%** of lines covered: 85 of 85.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Client.php) at `dafbbc2`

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
      7         use Closure;
      8         use Fiber;
      9         use Override;
     10         use Psr\Clock\ClockInterface;
     11         use Psr\EventDispatcher\EventDispatcherInterface;
     12         use Psr\Http\Client\ClientInterface;
     13         use Psr\Http\Message\RequestInterface;
     14         use Psr\Http\Message\ResponseFactoryInterface;
     15         use Psr\Http\Message\ResponseInterface;
     16         use Psr\Http\Message\StreamFactoryInterface;
     17         use Psr\Log\LoggerInterface;
     18         use PsrComponents\Clock\SystemClock;
     19         use PsrComponents\Http\Client\Exceptions\InvalidOption;
     20         use PsrComponents\Http\Client\Exceptions\NetworkError;
     21         use PsrComponents\Http\Client\Internal\Batch;
     22         use PsrComponents\Http\Client\Internal\Exchange;
     23         use PsrComponents\Http\Client\Internal\Io\Connection;
     24         use PsrComponents\Http\Client\Internal\Io\Connector;
     25         use PsrComponents\Http\Client\Internal\Io\Deadline;
     26         use PsrComponents\Http\Client\Internal\Io\Failure;
     27         use PsrComponents\Http\Client\Internal\Io\ForeignSuspension;
     28         use PsrComponents\Http\Client\Internal\Io\Loop;
     29         use PsrComponents\Http\Client\Internal\Io\Pool;
     30         use PsrComponents\Http\Client\Internal\Options;
     31         use PsrComponents\Http\Client\Internal\Redirects;
     32         use PsrComponents\Http\Client\Internal\RequestValidator;
     33         use PsrComponents\Http\Client\Internal\Retryable;
     34         use PsrComponents\Http\Client\Internal\Safety;
     35         use PsrComponents\Http\Factory\HttpFactory;
     36         use Random\Randomizer;
     37         use Throwable;
     38
     39         final readonly class Client implements ClientInterface
     40         {
     41             private Loop $loop;
     42
     43             private Exchange $exchange;
     44
     45             private Pool $pool;
     46
     47             private Redirects $follow;
     48
     49             /** @param list<string> $credentialHeaders */
+    50   483x      public function __construct(
     51                 private float $connectTimeout = 10,
     52                 private float $timeout = 30,
     53                 private int $redirects = 5,
     54                 private Tls $tls = new Tls(),
     55                 ResponseFactoryInterface $responseFactory = new HttpFactory(),
     56                 StreamFactoryInterface $streamFactory = new HttpFactory(),
     57                 ?int $maxBodySize = null,
     58                 ?int $maxCompressionRatio = 100,
     59                 private ?Closure $redirectPolicy = null,
     60                 int $connectionsPerOrigin = 6,
     61                 private Http2 $http2 = Http2::Negotiate,
     62                 array $credentialHeaders = [],
     63             ) {
+    64   483x          if (!is_finite($timeout)) {
+    65     2x              throw new InvalidOption('timeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 30', var_export($timeout, true)));
     66                 }
     67
+    68   481x          if ($timeout <= 0) {
+    69     2x              throw new InvalidOption('timeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 30', $timeout));
     70                 }
     71
+    72   479x          if (!is_finite($connectTimeout)) {
+    73     1x              throw new InvalidOption('connectTimeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 10', var_export($connectTimeout, true)));
     74                 }
     75
+    76   478x          if ($connectTimeout <= 0) {
+    77     1x              throw new InvalidOption('connectTimeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 10', $connectTimeout));
     78                 }
     79
+    80   477x          if ($redirects < 0) {
+    81     1x              throw new InvalidOption('redirects', sprintf('must be 0 or more; got %d. Pass 0 to return redirects instead of following them', $redirects));
     82                 }
     83
+    84   476x          if ($maxBodySize !== null && $maxBodySize < 0) {
+    85     1x              throw new InvalidOption('maxBodySize', sprintf('must be 0 or more; got %d. Pass null for no limit', $maxBodySize));
     86                 }
     87
+    88   475x          if ($maxCompressionRatio !== null && $maxCompressionRatio < 1) {
+    89     1x              throw new InvalidOption('maxCompressionRatio', sprintf('must be 1 or more; got %d. Pass null for no limit', $maxCompressionRatio));
     90                 }
     91
+    92   474x          if ($connectionsPerOrigin < 1) {
+    93     1x              throw new InvalidOption('connectionsPerOrigin', sprintf('must be 1 or more; got %d. Pass how many connections one origin may have open, such as 6', $connectionsPerOrigin));
     94                 }
     95
+    96   473x          $this->loop = new Loop();
+    97   473x          $credentials = Options::credentialHeaders($credentialHeaders);
+    98   470x          $this->exchange = new Exchange($responseFactory, $streamFactory, extension_loaded('zlib'), $maxBodySize, $maxCompressionRatio, $credentials);
+    99   470x          $this->follow = new Redirects($streamFactory, $credentials);
+   100   470x          $this->pool = new Pool(perOrigin: $connectionsPerOrigin, http2: $http2, credentials: $credentials);
    101             }
    102
    103             /** @param list<string> $redact */
+   104   136x      public static function resilient(
    105                 ?ClientInterface $client = null,
    106                 int $retries = 3,
    107                 float $maxElapsed = 60,
    108                 bool $circuitBreaker = false,
    109                 ClockInterface $clock = new SystemClock(),
    110                 ?EventDispatcherInterface $dispatcher = null,
    111                 ?LoggerInterface $logger = null,
    112                 array $redact = [],
    113                 Randomizer $randomizer = new Randomizer(),
    114             ): ClientInterface {
+   115   136x          $redact = Options::redact($redact);
+   116   135x          $stack = $client ?? new self();
    117
+   118   135x          if ($dispatcher instanceof EventDispatcherInterface || $logger instanceof LoggerInterface) {
+   119   131x              $stack = new ObservedClient($stack, $dispatcher, $logger, $redact);
    120                 }
    121
+   122   135x          if ($circuitBreaker) {
+   123   130x              $stack = new CircuitBreakingClient($stack, clock: $clock, dispatcher: $dispatcher, logger: $logger);
    124                 }
    125
+   126   135x          return new RetryingClient($stack, $retries, maxElapsed: $maxElapsed, clock: $clock, dispatcher: $dispatcher, logger: $logger, randomizer: $randomizer);
    127             }
    128
    129             /** @param iterable<array-key, RequestInterface> $requests */
+   130    62x      public static function concurrently(ClientInterface $client, iterable $requests, int $limit = 10): Responses
    131             {
+   132    62x          return Batch::send($client, $requests, $limit);
    133             }
    134
    135             #[Override]
+   136   469x      public function sendRequest(RequestInterface $request): ResponseInterface
    137             {
+   138   469x          $target = RequestValidator::check($request);
+   139   443x          $deadline = Deadline::in($this->timeout);
    140
+   141   443x          $send = function () use ($request, $target, $deadline): ResponseInterface {
+   142   443x              $current = $request;
    143
+   144   443x              for ($hop = 0; ; ++$hop) {
+   145   443x                  $response = $this->exchange($current, $deadline, $hop === 0 ? $target : null);
+   146   356x                  $next = $hop < $this->redirects ? $this->follow->next($request, $current, $response) : null;
    147
+   148   356x                  if ($next instanceof RequestInterface && !$this->allows($next, $response)) {
+   149     1x                      $next = null;
    150                         }
    151
+   152   354x                  if (!$next instanceof RequestInterface) {
+   153   351x                      return $response;
    154                         }
    155
+   156    12x                  $current = $next;
    157                     }
+   158   443x          };
    159
+   160   443x          if (Loop::active() instanceof Loop && Fiber::getCurrent() instanceof Fiber) {
+   161    38x              return $send();
    162                 }
    163
    164                 try {
+   165   416x              return $this->loop->run($send);
+   166   124x          } catch (ForeignSuspension $suspension) {
+   167     1x              throw Batch::refusal($suspension);
    168                 }
    169             }
    170
+   171    16x      private function allows(RequestInterface $next, ResponseInterface $redirect): bool
    172             {
+   173    16x          if (!$this->redirectPolicy instanceof Closure) {
+   174    10x              return true;
    175                 }
    176
+   177     6x          $verdict = ($this->redirectPolicy)($next, $redirect);
    178
+   179     4x          if (!is_bool($verdict)) {
+   180     1x              throw new InvalidOption('redirectPolicy', sprintf('must return true or false; it returned %s. Return true to follow the redirect or false to receive it', get_debug_type($verdict)));
    181                 }
    182
+   183     3x          return $verdict;
    184             }
    185
+   186   443x      private function exchange(RequestInterface $request, Deadline $deadline, ?string $target): ResponseInterface
    187             {
+   188   443x          $origin = Connector::origin($request->getUri());
+   189   443x          $reused = $this->acquire($request, $origin, $deadline);
+   190   443x          $connection = null;
+   191   443x          $avoid = null;
    192
    193                 try {
+   194   443x              $connection = $reused ?? $this->open($request, $origin, $deadline);
    195
+   196   429x              return $this->over($connection, $request, $deadline, $target);
+   197   153x          } catch (Retryable $retry) {
+   198    16x              if (!($retry->unprocessed ? Safety::resendable($request) : $reused instanceof Connection && self::repeatable($request))) {
+   199     5x                  throw $retry->error;
    200                     }
    201
+   202    11x              $avoid = $retry->unprocessed ? $connection : null;
+   203   137x          } catch (NetworkError $error) {
+   204    45x              if (!$reused instanceof Connection || $reused->protocol === '2' || $error->failure !== NetworkFailure::Closed || $reused->received || !self::repeatable($request)) {
+   205    33x                  throw $error;
    206                     }
    207                 }
    208
    209                 try {
+   210    23x              return $this->over($this->acquire($request, $origin, $deadline, !$avoid instanceof Connection, $avoid) ?? $this->open($request, $origin, $deadline), $request, $deadline, $target);
+   211     1x          } catch (Retryable $retry) {
+   212     1x              throw $retry->error;
    213                 }
    214             }
    215
+   216   443x      private function open(RequestInterface $request, string $origin, Deadline $deadline): Connection
    217             {
    218                 try {
+   219   443x              $connection = Connector::open($request->getUri(), $this->tls, $this->connectTimeout, $deadline, $this->http2);
+   220    15x          } catch (Throwable $error) {
+   221    15x              $this->pool->failed($origin, $error instanceof Failure ? $error : null);
    222
+   223    15x              throw $error instanceof Failure ? new NetworkError($request, $error->failure, false, $error->getMessage()) : $error;
    224                 }
    225
+   226   429x          $this->pool->opened($connection);
    227
+   228   429x          return $connection;
    229             }
    230
+   231   443x      private function acquire(RequestInterface $request, string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
    232             {
    233                 try {
+   234   443x              return $this->pool->acquire($origin, $deadline, $fresh, $avoid);
+   235     3x          } catch (Failure $failure) {
+   236     3x              throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
    237                 }
    238             }
    239
+   240   429x      private function over(Connection $connection, RequestInterface $request, Deadline $deadline, ?string $target): ResponseInterface
    241             {
    242                 try {
+   243   429x              $response = $this->exchange->send($request, $connection, $deadline, $target);
+   244   138x          } catch (Throwable $error) {
+   245   138x              $connection->protocol === '2' ? $this->pool->finished($connection) : $this->pool->discard($connection);
    246
+   247   138x              throw $error;
    248                 }
    249
+   250   356x          $connection->protocol === '2' ? $this->pool->finished($connection) : $this->pool->release($connection);
    251
+   252   356x          return $response;
    253             }
    254
+   255    16x      private static function repeatable(RequestInterface $request): bool
    256             {
+   257    16x          return in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'], true) && Safety::resendable($request);
    258             }
    259         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
