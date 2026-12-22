[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-client](../README.md) / [src](README.md) / `Client.php`

# `packages/http-client/src/Client.php`

**100.0%** of lines covered: 92 of 92.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Client.php) at `ec97527`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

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
     21         use PsrComponents\Http\Client\Exceptions\RequestError;
     22         use PsrComponents\Http\Client\Internal\Batch;
     23         use PsrComponents\Http\Client\Internal\Exchange;
     24         use PsrComponents\Http\Client\Internal\Http3\Requirements;
     25         use PsrComponents\Http\Client\Internal\Io\Connection;
     26         use PsrComponents\Http\Client\Internal\Io\Connector;
     27         use PsrComponents\Http\Client\Internal\Io\Deadline;
     28         use PsrComponents\Http\Client\Internal\Io\Failure;
     29         use PsrComponents\Http\Client\Internal\Io\ForeignSuspension;
     30         use PsrComponents\Http\Client\Internal\Io\Loop;
     31         use PsrComponents\Http\Client\Internal\Io\Pool;
     32         use PsrComponents\Http\Client\Internal\Options;
     33         use PsrComponents\Http\Client\Internal\Redirects;
     34         use PsrComponents\Http\Client\Internal\RequestValidator;
     35         use PsrComponents\Http\Client\Internal\Retryable;
     36         use PsrComponents\Http\Client\Internal\Safety;
     37         use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
     38         use PsrComponents\Http\Factory\HttpFactory;
     39         use Random\Randomizer;
     40         use Throwable;
     41
     42         final readonly class Client implements ClientInterface
     43         {
     44             private Loop $loop;
     45
     46             private Exchange $exchange;
     47
     48             private Pool $pool;
     49
     50             private Redirects $follow;
     51
     52             /** @param list<string> $credentialHeaders */
+    53   600x      public function __construct(
     54                 private float $connectTimeout = 10,
     55                 private float $timeout = 30,
     56                 private int $redirects = 5,
     57                 private Tls $tls = new Tls(),
     58                 ResponseFactoryInterface $responseFactory = new HttpFactory(),
     59                 StreamFactoryInterface $streamFactory = new HttpFactory(),
     60                 ?int $maxBodySize = null,
     61                 ?int $maxCompressionRatio = 100,
     62                 private ?Closure $redirectPolicy = null,
     63                 int $connectionsPerOrigin = 6,
     64                 private Http2 $http2 = Http2::Negotiate,
     65                 array $credentialHeaders = [],
     66                 private Http3 $http3 = Http3::Off,
     67             ) {
+    68   600x          if (!is_finite($timeout)) {
+    69     2x              throw new InvalidOption('timeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 30', var_export($timeout, true)));
     70                 }
     71
+    72   598x          if ($timeout <= 0) {
+    73     2x              throw new InvalidOption('timeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 30', $timeout));
     74                 }
     75
+    76   596x          if (!is_finite($connectTimeout)) {
+    77     1x              throw new InvalidOption('connectTimeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 10', var_export($connectTimeout, true)));
     78                 }
     79
+    80   595x          if ($connectTimeout <= 0) {
+    81     1x              throw new InvalidOption('connectTimeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 10', $connectTimeout));
     82                 }
     83
+    84   594x          if ($redirects < 0) {
+    85     1x              throw new InvalidOption('redirects', sprintf('must be 0 or more; got %d. Pass 0 to return redirects instead of following them', $redirects));
     86                 }
     87
+    88   593x          if ($maxBodySize !== null && $maxBodySize < 0) {
+    89     1x              throw new InvalidOption('maxBodySize', sprintf('must be 0 or more; got %d. Pass null for no limit', $maxBodySize));
     90                 }
     91
+    92   592x          if ($maxCompressionRatio !== null && $maxCompressionRatio < 1) {
+    93     1x              throw new InvalidOption('maxCompressionRatio', sprintf('must be 1 or more; got %d. Pass null for no limit', $maxCompressionRatio));
     94                 }
     95
+    96   591x          if ($connectionsPerOrigin < 1) {
+    97     1x              throw new InvalidOption('connectionsPerOrigin', sprintf('must be 1 or more; got %d. Pass how many connections one origin may have open, such as 6', $connectionsPerOrigin));
     98                 }
     99
+   100   590x          $problem = $http3 === Http3::Only ? Requirements::problem($tls, Capabilities::detect(), PHP_OS_FAMILY, ini_get(...)) : null;
    101
+   102   590x          if ($problem !== null) {
+   103     1x              throw new InvalidOption('http3', $problem);
    104                 }
    105
+   106   590x          $this->loop = new Loop();
+   107   590x          $credentials = Options::credentialHeaders($credentialHeaders);
+   108   587x          $this->exchange = new Exchange($responseFactory, $streamFactory, extension_loaded('zlib'), $maxBodySize, $maxCompressionRatio, $credentials);
+   109   587x          $this->follow = new Redirects($streamFactory, $credentials);
+   110   587x          $this->pool = new Pool(perOrigin: $connectionsPerOrigin, http2: $http2, credentials: $credentials, http3: $http3);
    111             }
    112
    113             /** @param list<string> $redact */
+   114   179x      public static function resilient(
    115                 ?ClientInterface $client = null,
    116                 int $retries = 3,
    117                 float $maxElapsed = 60,
    118                 bool $circuitBreaker = false,
    119                 ClockInterface $clock = new SystemClock(),
    120                 ?EventDispatcherInterface $dispatcher = null,
    121                 ?LoggerInterface $logger = null,
    122                 array $redact = [],
    123                 Randomizer $randomizer = new Randomizer(),
    124             ): ClientInterface {
+   125   179x          $redact = Options::redact($redact);
+   126   178x          $stack = $client ?? new self();
    127
+   128   178x          if ($dispatcher instanceof EventDispatcherInterface || $logger instanceof LoggerInterface) {
+   129   174x              $stack = new ObservedClient($stack, $dispatcher, $logger, $redact);
    130                 }
    131
+   132   178x          if ($circuitBreaker) {
+   133   173x              $stack = new CircuitBreakingClient($stack, clock: $clock, dispatcher: $dispatcher, logger: $logger);
    134                 }
    135
+   136   178x          return new RetryingClient($stack, $retries, maxElapsed: $maxElapsed, clock: $clock, dispatcher: $dispatcher, logger: $logger, randomizer: $randomizer);
    137             }
    138
    139             /** @param iterable<array-key, RequestInterface> $requests */
+   140    68x      public static function concurrently(ClientInterface $client, iterable $requests, int $limit = 10): Responses
    141             {
+   142    68x          return Batch::send($client, $requests, $limit);
    143             }
    144
    145             #[Override]
+   146   584x      public function sendRequest(RequestInterface $request): ResponseInterface
    147             {
+   148   584x          $target = RequestValidator::check($request);
+   149   556x          $deadline = Deadline::in($this->timeout);
    150
+   151   556x          $send = function () use ($request, $target, $deadline): ResponseInterface {
+   152   556x              $current = $request;
    153
+   154   556x              for ($hop = 0; ; ++$hop) {
+   155   556x                  $response = $this->exchange($current, $deadline, $hop === 0 ? $target : null);
+   156   453x                  $next = $hop < $this->redirects ? $this->follow->next($request, $current, $response) : null;
    157
+   158   453x                  if ($next instanceof RequestInterface && !$this->allows($next, $response)) {
+   159     1x                      $next = null;
    160                         }
    161
+   162   451x                  if (!$next instanceof RequestInterface) {
+   163   448x                      return $response;
    164                         }
    165
+   166    13x                  $current = $next;
    167                     }
+   168   556x          };
    169
+   170   556x          if (Loop::active() instanceof Loop && Fiber::getCurrent() instanceof Fiber) {
+   171    44x              return $send();
    172                 }
    173
    174                 try {
+   175   523x              return $this->loop->run($send);
+   176   141x          } catch (ForeignSuspension $suspension) {
+   177     1x              throw Batch::refusal($suspension);
    178                 }
    179             }
    180
+   181    17x      private function allows(RequestInterface $next, ResponseInterface $redirect): bool
    182             {
+   183    17x          if (!$this->redirectPolicy instanceof Closure) {
+   184    11x              return true;
    185                 }
    186
+   187     6x          $verdict = ($this->redirectPolicy)($next, $redirect);
    188
+   189     4x          if (!is_bool($verdict)) {
+   190     1x              throw new InvalidOption('redirectPolicy', sprintf('must return true or false; it returned %s. Return true to follow the redirect or false to receive it', get_debug_type($verdict)));
    191                 }
    192
+   193     3x          return $verdict;
    194             }
    195
+   196   556x      private function exchange(RequestInterface $request, Deadline $deadline, ?string $target): ResponseInterface
    197             {
+   198   556x          if ($this->http3 === Http3::Only && strtolower($request->getUri()->getScheme()) !== 'https') {
+   199     1x              throw new RequestError($request, sprintf('HTTP/3 needs https://, but this request is to http://%s. Send it to an https:// URL, or use a client with http3: Http3::Off for plain-http origins', $request->getUri()->getAuthority()));
    200                 }
    201
+   202   555x          $origin = Connector::origin($request->getUri());
+   203   555x          $reused = $this->acquire($request, $origin, $deadline);
+   204   555x          $connection = null;
+   205   555x          $avoid = null;
    206
    207                 try {
+   208   555x              $connection = $reused ?? $this->open($request, $origin, $deadline);
    209
+   210   533x              return $this->over($connection, $request, $deadline, $target);
+   211   175x          } catch (Retryable $retry) {
+   212    21x              if (!($retry->unprocessed ? Safety::resendable($request) : $reused instanceof Connection && self::repeatable($request))) {
+   213     6x                  throw $retry->error;
    214                     }
    215
+   216    15x              $avoid = $retry->unprocessed ? $connection : null;
+   217   154x          } catch (NetworkError $error) {
+   218    53x              if (!$reused instanceof Connection || $reused->shared() || $error->failure !== NetworkFailure::Closed || $reused->received || !self::repeatable($request)) {
+   219    41x                  throw $error;
    220                     }
    221                 }
    222
    223                 try {
+   224    27x              return $this->over($this->acquire($request, $origin, $deadline, !$avoid instanceof Connection, $avoid) ?? $this->open($request, $origin, $deadline), $request, $deadline, $target);
+   225     1x          } catch (Retryable $retry) {
+   226     1x              throw $retry->error;
    227                 }
    228             }
    229
+   230   555x      private function open(RequestInterface $request, string $origin, Deadline $deadline): Connection
    231             {
    232                 try {
+   233   555x              $connection = $this->http3 === Http3::Only
+   234   111x                  ? Connector::quic($request->getUri(), $this->tls, $this->connectTimeout, $deadline)
+   235   444x                  : Connector::open($request->getUri(), $this->tls, $this->connectTimeout, $deadline, $this->http2);
+   236   533x              $this->pool->opened($connection);
+   237    23x          } catch (Throwable $error) {
+   238    23x              $this->pool->failed($origin, $error instanceof Failure ? $error : null);
    239
+   240    23x              throw $error instanceof Failure ? new NetworkError($request, $error->failure, false, $error->getMessage()) : $error;
    241                 }
    242
+   243   533x          return $connection;
    244             }
    245
+   246   555x      private function acquire(RequestInterface $request, string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
    247             {
    248                 try {
+   249   555x              return $this->pool->acquire($origin, $deadline, $fresh, $avoid);
+   250     3x          } catch (Failure $failure) {
+   251     3x              throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
    252                 }
    253             }
    254
+   255   533x      private function over(Connection $connection, RequestInterface $request, Deadline $deadline, ?string $target): ResponseInterface
    256             {
    257                 try {
+   258   533x              $response = $this->exchange->send($request, $connection, $deadline, $target);
+   259   152x          } catch (Throwable $error) {
+   260   152x              $connection->shared() ? $this->pool->finished($connection) : $this->pool->discard($connection);
    261
+   262   152x              throw $error;
    263                 }
    264
+   265   453x          $connection->shared() ? $this->pool->finished($connection) : $this->pool->release($connection);
    266
+   267   453x          return $response;
    268             }
    269
+   270    20x      private static function repeatable(RequestInterface $request): bool
    271             {
+   272    20x          return in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'], true) && Safety::resendable($request);
    273             }
    274         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
