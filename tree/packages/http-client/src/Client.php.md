[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-client](../README.md) / [src](README.md) / `Client.php`

# `packages/http-client/src/Client.php`

**100.0%** of lines covered: 103 of 103.

[View on GitHub](https://github.com/psr-components/psr-components/blob/94862ec5f57e9298a4a4c37df6beb63650386c4d/packages/http-client/src/Client.php) at `94862ec`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#57 feat\(http-client\): Http3::Negotiate with Alt-Svc](https://github.com/psr-components/psr-components/pull/57) |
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
     18         use Psr\SimpleCache\CacheInterface;
     19         use PsrComponents\Clock\SystemClock;
     20         use PsrComponents\Http\Client\Exceptions\InvalidOption;
     21         use PsrComponents\Http\Client\Exceptions\NetworkError;
     22         use PsrComponents\Http\Client\Exceptions\RequestError;
     23         use PsrComponents\Http\Client\Internal\AltSvc\Registry;
     24         use PsrComponents\Http\Client\Internal\Batch;
     25         use PsrComponents\Http\Client\Internal\Exchange;
     26         use PsrComponents\Http\Client\Internal\Http3\Requirements;
     27         use PsrComponents\Http\Client\Internal\Io\Connection;
     28         use PsrComponents\Http\Client\Internal\Io\Connector;
     29         use PsrComponents\Http\Client\Internal\Io\Deadline;
     30         use PsrComponents\Http\Client\Internal\Io\Failure;
     31         use PsrComponents\Http\Client\Internal\Io\ForeignSuspension;
     32         use PsrComponents\Http\Client\Internal\Io\Loop;
     33         use PsrComponents\Http\Client\Internal\Io\Pool;
     34         use PsrComponents\Http\Client\Internal\Io\Race;
     35         use PsrComponents\Http\Client\Internal\Options;
     36         use PsrComponents\Http\Client\Internal\Redirects;
     37         use PsrComponents\Http\Client\Internal\RequestValidator;
     38         use PsrComponents\Http\Client\Internal\Retryable;
     39         use PsrComponents\Http\Client\Internal\Safety;
     40         use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
     41         use PsrComponents\Http\Factory\HttpFactory;
     42         use Random\Randomizer;
     43         use Throwable;
     44
     45         final readonly class Client implements ClientInterface
     46         {
     47             private Loop $loop;
     48
     49             private Exchange $exchange;
     50
     51             private Pool $pool;
     52
     53             private Redirects $follow;
     54
     55             private ?Registry $registry;
     56
     57             /** @param list<string> $credentialHeaders */
+    58   624x      public function __construct(
     59                 private float $connectTimeout = 10,
     60                 private float $timeout = 30,
     61                 private int $redirects = 5,
     62                 private Tls $tls = new Tls(),
     63                 ResponseFactoryInterface $responseFactory = new HttpFactory(),
     64                 StreamFactoryInterface $streamFactory = new HttpFactory(),
     65                 ?int $maxBodySize = null,
     66                 ?int $maxCompressionRatio = 100,
     67                 private ?Closure $redirectPolicy = null,
     68                 int $connectionsPerOrigin = 6,
     69                 private Http2 $http2 = Http2::Negotiate,
     70                 array $credentialHeaders = [],
     71                 private Http3 $http3 = Http3::Off,
     72                 ?CacheInterface $altSvc = null,
     73             ) {
+    74   624x          if (!is_finite($timeout)) {
+    75     2x              throw new InvalidOption('timeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 30', var_export($timeout, true)));
     76                 }
     77
+    78   622x          if ($timeout <= 0) {
+    79     2x              throw new InvalidOption('timeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 30', $timeout));
     80                 }
     81
+    82   620x          if (!is_finite($connectTimeout)) {
+    83     1x              throw new InvalidOption('connectTimeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 10', var_export($connectTimeout, true)));
     84                 }
     85
+    86   619x          if ($connectTimeout <= 0) {
+    87     1x              throw new InvalidOption('connectTimeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 10', $connectTimeout));
     88                 }
     89
+    90   618x          if ($redirects < 0) {
+    91     1x              throw new InvalidOption('redirects', sprintf('must be 0 or more; got %d. Pass 0 to return redirects instead of following them', $redirects));
     92                 }
     93
+    94   617x          if ($maxBodySize !== null && $maxBodySize < 0) {
+    95     1x              throw new InvalidOption('maxBodySize', sprintf('must be 0 or more; got %d. Pass null for no limit', $maxBodySize));
     96                 }
     97
+    98   616x          if ($maxCompressionRatio !== null && $maxCompressionRatio < 1) {
+    99     1x              throw new InvalidOption('maxCompressionRatio', sprintf('must be 1 or more; got %d. Pass null for no limit', $maxCompressionRatio));
    100                 }
    101
+   102   615x          if ($connectionsPerOrigin < 1) {
+   103     1x              throw new InvalidOption('connectionsPerOrigin', sprintf('must be 1 or more; got %d. Pass how many connections one origin may have open, such as 6', $connectionsPerOrigin));
    104                 }
    105
+   106   614x          $problem = $http3 === Http3::Off ? null : Requirements::problem($tls, Capabilities::detect(), PHP_OS_FAMILY, ini_get(...));
    107
+   108   614x          if ($problem !== null && $http3 === Http3::Only) {
+   109     2x              throw new InvalidOption('http3', $problem);
    110                 }
    111
+   112   614x          $this->loop = new Loop();
+   113   614x          $credentials = Options::credentialHeaders($credentialHeaders);
+   114   611x          $this->exchange = new Exchange($responseFactory, $streamFactory, extension_loaded('zlib'), $maxBodySize, $maxCompressionRatio, $credentials);
+   115   611x          $this->follow = new Redirects($streamFactory, $credentials);
+   116   611x          $this->registry = $http3 === Http3::Negotiate && $problem === null ? new Registry($altSvc) : null;
+   117   611x          $this->pool = new Pool(perOrigin: $connectionsPerOrigin, http2: $http2, credentials: $credentials, http3: $http3 === Http3::Negotiate && $problem !== null ? Http3::Off : $http3);
    118             }
    119
    120             /** @param list<string> $redact */
+   121   179x      public static function resilient(
    122                 ?ClientInterface $client = null,
    123                 int $retries = 3,
    124                 float $maxElapsed = 60,
    125                 bool $circuitBreaker = false,
    126                 ClockInterface $clock = new SystemClock(),
    127                 ?EventDispatcherInterface $dispatcher = null,
    128                 ?LoggerInterface $logger = null,
    129                 array $redact = [],
    130                 Randomizer $randomizer = new Randomizer(),
    131             ): ClientInterface {
+   132   179x          $redact = Options::redact($redact);
+   133   178x          $stack = $client ?? new self();
    134
+   135   178x          if ($dispatcher instanceof EventDispatcherInterface || $logger instanceof LoggerInterface) {
+   136   174x              $stack = new ObservedClient($stack, $dispatcher, $logger, $redact);
    137                 }
    138
+   139   178x          if ($circuitBreaker) {
+   140   173x              $stack = new CircuitBreakingClient($stack, clock: $clock, dispatcher: $dispatcher, logger: $logger);
    141                 }
    142
+   143   178x          return new RetryingClient($stack, $retries, maxElapsed: $maxElapsed, clock: $clock, dispatcher: $dispatcher, logger: $logger, randomizer: $randomizer);
    144             }
    145
    146             /** @param iterable<array-key, RequestInterface> $requests */
+   147    70x      public static function concurrently(ClientInterface $client, iterable $requests, int $limit = 10): Responses
    148             {
+   149    70x          return Batch::send($client, $requests, $limit);
    150             }
    151
    152             #[Override]
+   153   607x      public function sendRequest(RequestInterface $request): ResponseInterface
    154             {
+   155   607x          $target = RequestValidator::check($request);
+   156   579x          $deadline = Deadline::in($this->timeout);
    157
+   158   579x          $send = function () use ($request, $target, $deadline): ResponseInterface {
+   159   579x              $current = $request;
    160
+   161   579x              for ($hop = 0; ; ++$hop) {
+   162   579x                  $response = $this->exchange($current, $deadline, $hop === 0 ? $target : null);
    163
+   164   476x                  if ($this->registry instanceof Registry && $response->hasHeader('Alt-Svc')) {
+   165     9x                      $this->registry->learn(Connector::origin($current->getUri()), $response->getHeaderLine('Alt-Svc'));
    166                         }
    167
+   168   476x                  $next = $hop < $this->redirects ? $this->follow->next($request, $current, $response) : null;
    169
+   170   476x                  if ($next instanceof RequestInterface && !$this->allows($next, $response)) {
+   171     1x                      $next = null;
    172                         }
    173
+   174   474x                  if (!$next instanceof RequestInterface) {
+   175   471x                      return $response;
    176                         }
    177
+   178    14x                  $current = $next;
    179                     }
+   180   579x          };
    181
+   182   579x          if (Loop::active() instanceof Loop && Fiber::getCurrent() instanceof Fiber) {
+   183    46x              return $send();
    184                 }
    185
    186                 try {
+   187   544x              return $this->loop->run($send);
+   188   147x          } catch (ForeignSuspension $suspension) {
+   189     1x              throw Batch::refusal($suspension);
    190                 }
    191             }
    192
+   193    18x      private function allows(RequestInterface $next, ResponseInterface $redirect): bool
    194             {
+   195    18x          if (!$this->redirectPolicy instanceof Closure) {
+   196    12x              return true;
    197                 }
    198
+   199     6x          $verdict = ($this->redirectPolicy)($next, $redirect);
    200
+   201     4x          if (!is_bool($verdict)) {
+   202     1x              throw new InvalidOption('redirectPolicy', sprintf('must return true or false; it returned %s. Return true to follow the redirect or false to receive it', get_debug_type($verdict)));
    203                 }
    204
+   205     3x          return $verdict;
    206             }
    207
+   208   579x      private function exchange(RequestInterface $request, Deadline $deadline, ?string $target): ResponseInterface
    209             {
+   210   579x          if ($this->http3 === Http3::Only && strtolower($request->getUri()->getScheme()) !== 'https') {
+   211     1x              throw new RequestError($request, sprintf('HTTP/3 needs https://, but this request is to http://%s. Send it to an https:// URL, or use a client with http3: Http3::Off for plain-http origins', $request->getUri()->getAuthority()));
    212                 }
    213
+   214   578x          $origin = Connector::origin($request->getUri());
+   215   578x          $reused = $this->acquire($request, $origin, $deadline);
+   216   578x          $connection = null;
+   217   578x          $avoid = null;
    218
    219                 try {
+   220   578x              $connection = $reused ?? $this->open($request, $origin, $deadline);
    221
+   222   556x              return $this->over($connection, $request, $deadline, $target, !$reused instanceof Connection);
+   223   181x          } catch (Retryable $retry) {
+   224    23x              if (!($retry->unprocessed ? Safety::resendable($request) : $reused instanceof Connection && self::repeatable($request))) {
+   225     7x                  throw $retry->error;
    226                     }
    227
+   228    16x              $avoid = $retry->unprocessed ? $connection : null;
+   229   158x          } catch (NetworkError $error) {
+   230    57x              if (!$reused instanceof Connection || $reused->shared() || $error->failure !== NetworkFailure::Closed || $reused->received || !self::repeatable($request)) {
+   231    44x                  throw $error;
    232                     }
    233                 }
    234
    235                 try {
+   236    29x              $retried = $this->acquire($request, $origin, $deadline, !$avoid instanceof Connection, $avoid);
    237
+   238    29x              return $this->over($retried ?? $this->open($request, $origin, $deadline), $request, $deadline, $target, !$retried instanceof Connection);
+   239     3x          } catch (Retryable $retry) {
+   240     2x              throw $retry->error;
    241                 }
    242             }
    243
+   244   578x      private function open(RequestInterface $request, string $origin, Deadline $deadline): Connection
    245             {
    246                 try {
+   247   578x              $registry = $this->registry;
+   248   556x              $connection = match (true) {
+   249   578x                  $this->http3 === Http3::Only => Connector::quic($request->getUri(), $this->tls, $this->connectTimeout, $deadline),
+   250   464x                  $registry instanceof Registry && str_starts_with($origin, 'https://') && $registry->usable($origin) => Race::connect($request->getUri(), $this->tls, $this->connectTimeout, $deadline, $this->http2, static fn() => $registry->broken($origin)),
+   251   460x                  default => Connector::open($request->getUri(), $this->tls, $this->connectTimeout, $deadline, $this->http2),
    252                     };
+   253   556x              $this->pool->opened($connection);
+   254    24x          } catch (Throwable $error) {
+   255    24x              $this->pool->failed($origin, $error instanceof Failure ? $error : null);
    256
+   257    24x              throw $error instanceof Failure ? new NetworkError($request, $error->failure, false, $error->getMessage()) : $error;
    258                 }
    259
+   260   556x          return $connection;
    261             }
    262
+   263   578x      private function acquire(RequestInterface $request, string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
    264             {
    265                 try {
+   266   578x              return $this->pool->acquire($origin, $deadline, $fresh, $avoid);
+   267     3x          } catch (Failure $failure) {
+   268     3x              throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
    269                 }
    270             }
    271
+   272   556x      private function over(Connection $connection, RequestInterface $request, Deadline $deadline, ?string $target, bool $opened): ResponseInterface
    273             {
+   274   556x          $answered = false;
    275
    276                 try {
+   277   556x              $response = $this->exchange->send($request, $connection, $deadline, $target, $answered);
+   278   158x          } catch (Throwable $error) {
+   279   158x              $failed = $error instanceof Retryable && !$error->unprocessed ? $error->error : $error;
    280
+   281   158x              if ($opened && !$answered && $failed instanceof NetworkError && $connection->protocol === '3' && $this->registry instanceof Registry) {
+   282     4x                  $this->registry->broken($connection->origin);
+   283     4x                  $connection->reusable = false;
    284                     }
    285
+   286   158x              $connection->shared() ? $this->pool->finished($connection) : $this->pool->discard($connection);
    287
+   288   158x              throw $error;
    289                 }
    290
+   291   476x          $connection->shared() ? $this->pool->finished($connection) : $this->pool->release($connection);
    292
+   293   476x          return $response;
    294             }
    295
+   296    21x      private static function repeatable(RequestInterface $request): bool
    297             {
+   298    21x          return in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'], true) && Safety::resendable($request);
    299             }
    300         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
