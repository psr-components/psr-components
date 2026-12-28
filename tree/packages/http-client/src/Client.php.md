[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-client](../README.md) / [src](README.md) / `Client.php`

# `packages/http-client/src/Client.php`

**100.0%** of lines covered: 104 of 104.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Client.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
      8         use Override;
      9         use Psr\Clock\ClockInterface;
     10         use Psr\EventDispatcher\EventDispatcherInterface;
     11         use Psr\Http\Client\ClientInterface;
     12         use Psr\Http\Message\RequestInterface;
     13         use Psr\Http\Message\ResponseFactoryInterface;
     14         use Psr\Http\Message\ResponseInterface;
     15         use Psr\Http\Message\StreamFactoryInterface;
     16         use Psr\Log\LoggerInterface;
     17         use Psr\SimpleCache\CacheInterface;
     18         use PsrComponents\Clock\SystemClock;
     19         use PsrComponents\Http\Client\Exceptions\InvalidOption;
     20         use PsrComponents\Http\Client\Exceptions\NetworkError;
     21         use PsrComponents\Http\Client\Exceptions\RequestError;
     22         use PsrComponents\Http\Client\Internal\AltSvc\Registry;
     23         use PsrComponents\Http\Client\Internal\Batch;
     24         use PsrComponents\Http\Client\Internal\Exchange;
     25         use PsrComponents\Http\Client\Internal\Http3\Requirements;
     26         use PsrComponents\Http\Client\Internal\Io\Connection;
     27         use PsrComponents\Http\Client\Internal\Io\Connector;
     28         use PsrComponents\Http\Client\Internal\Io\Deadline;
     29         use PsrComponents\Http\Client\Internal\Io\Failure;
     30         use PsrComponents\Http\Client\Internal\Io\Pool;
     31         use PsrComponents\Http\Client\Internal\Io\Race;
     32         use PsrComponents\Http\Client\Internal\Options;
     33         use PsrComponents\Http\Client\Internal\Redirects;
     34         use PsrComponents\Http\Client\Internal\RequestValidator;
     35         use PsrComponents\Http\Client\Internal\Retryable;
     36         use PsrComponents\Http\Client\Internal\Runner;
     37         use PsrComponents\Http\Client\Internal\Safety;
     38         use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
     39         use PsrComponents\Http\Factory\HttpFactory;
     40         use Random\Randomizer;
     41         use Throwable;
     42
     43         final readonly class Client implements ClientInterface
     44         {
     45             private Exchange $exchange;
     46
     47             private Pool $pool;
     48
     49             private Redirects $follow;
     50
     51             private ?Registry $registry;
     52
     53             /** @param list<string> $credentialHeaders */
+    54   689x      public function __construct(
     55                 private float $connectTimeout = 10,
     56                 private float $timeout = 30,
     57                 private int $redirects = 5,
     58                 private Tls $tls = new Tls(),
     59                 ResponseFactoryInterface $responseFactory = new HttpFactory(),
     60                 StreamFactoryInterface $streamFactory = new HttpFactory(),
     61                 ?int $maxBodySize = null,
     62                 ?int $maxCompressionRatio = 100,
     63                 private ?Closure $redirectPolicy = null,
     64                 int $connectionsPerOrigin = 6,
     65                 private Http2 $http2 = Http2::Negotiate,
     66                 array $credentialHeaders = [],
     67                 private Http3 $http3 = Http3::Off,
     68                 ?CacheInterface $altSvc = null,
     69             ) {
+    70   689x          if (!is_finite($timeout)) {
+    71     2x              throw new InvalidOption('timeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 30', var_export($timeout, true)));
     72                 }
     73
+    74   687x          if ($timeout <= 0) {
+    75     2x              throw new InvalidOption('timeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 30', $timeout));
     76                 }
     77
+    78   685x          if (!is_finite($connectTimeout)) {
+    79     1x              throw new InvalidOption('connectTimeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 10', var_export($connectTimeout, true)));
     80                 }
     81
+    82   684x          if ($connectTimeout <= 0) {
+    83     1x              throw new InvalidOption('connectTimeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 10', $connectTimeout));
     84                 }
     85
+    86   683x          if ($redirects < 0) {
+    87     1x              throw new InvalidOption('redirects', sprintf('must be 0 or more; got %d. Pass 0 to return redirects instead of following them', $redirects));
     88                 }
     89
+    90   682x          if ($maxBodySize !== null && $maxBodySize < 0) {
+    91     1x              throw new InvalidOption('maxBodySize', sprintf('must be 0 or more; got %d. Pass null for no limit', $maxBodySize));
     92                 }
     93
+    94   681x          if ($maxCompressionRatio !== null && $maxCompressionRatio < 1) {
+    95     1x              throw new InvalidOption('maxCompressionRatio', sprintf('must be 1 or more; got %d. Pass null for no limit', $maxCompressionRatio));
     96                 }
     97
+    98   680x          if ($connectionsPerOrigin < 1) {
+    99     1x              throw new InvalidOption('connectionsPerOrigin', sprintf('must be 1 or more; got %d. Pass how many connections one origin may have open, such as 6', $connectionsPerOrigin));
    100                 }
    101
+   102   679x          $problem = $http3 === Http3::Off ? null : Requirements::problem($tls, Capabilities::detect(), PHP_OS_FAMILY, ini_get(...));
    103
+   104   679x          if ($problem !== null && $http3 === Http3::Only) {
+   105     2x              throw new InvalidOption('http3', $problem);
    106                 }
    107
+   108   679x          $credentials = Options::credentialHeaders($credentialHeaders);
+   109   676x          $this->exchange = new Exchange($responseFactory, $streamFactory, extension_loaded('zlib'), $maxBodySize, $maxCompressionRatio, $credentials);
+   110   676x          $this->follow = new Redirects($streamFactory, $credentials);
+   111   676x          $this->registry = $http3 === Http3::Negotiate && $problem === null ? new Registry($altSvc) : null;
+   112   676x          $this->pool = new Pool(perOrigin: $connectionsPerOrigin, http2: $http2, credentials: $credentials, http3: $http3 === Http3::Negotiate && $problem !== null ? Http3::Off : $http3);
    113             }
    114
    115             /** @param list<string> $redact */
+   116   181x      public static function resilient(
    117                 ?ClientInterface $client = null,
    118                 int $retries = 3,
    119                 float $maxElapsed = 60,
    120                 bool $circuitBreaker = false,
    121                 ClockInterface $clock = new SystemClock(),
    122                 ?EventDispatcherInterface $dispatcher = null,
    123                 ?LoggerInterface $logger = null,
    124                 array $redact = [],
    125                 Randomizer $randomizer = new Randomizer(),
    126             ): ClientInterface {
+   127   181x          $redact = Options::redact($redact);
+   128   180x          $stack = $client ?? new self();
    129
+   130   180x          if ($dispatcher instanceof EventDispatcherInterface || $logger instanceof LoggerInterface) {
+   131   174x              $stack = new ObservedClient($stack, $dispatcher, $logger, $redact);
    132                 }
    133
+   134   180x          if ($circuitBreaker) {
+   135   173x              $stack = new CircuitBreakingClient($stack, clock: $clock, dispatcher: $dispatcher, logger: $logger);
    136                 }
    137
+   138   180x          return new RetryingClient($stack, $retries, maxElapsed: $maxElapsed, clock: $clock, dispatcher: $dispatcher, logger: $logger, randomizer: $randomizer);
    139             }
    140
    141             /** @param iterable<array-key, RequestInterface> $requests */
+   142    94x      public static function concurrently(ClientInterface $client, iterable $requests, int $limit = 10): Responses
    143             {
+   144    94x          return Batch::send($client, $requests, $limit);
    145             }
    146
    147             #[Override]
+   148   672x      public function sendRequest(RequestInterface $request): ResponseInterface
    149             {
+   150   672x          $target = RequestValidator::check($request);
+   151   644x          $deadline = Deadline::in($this->timeout);
    152
+   153   644x          $send = function () use ($request, $target, $deadline): ResponseInterface {
+   154   644x              $current = $request;
    155
+   156   644x              for ($hop = 0; ; ++$hop) {
+   157   644x                  $response = $this->exchange($current, $deadline, $hop === 0 ? $target : null);
    158
+   159   510x                  if ($this->registry instanceof Registry && $response->hasHeader('Alt-Svc')) {
+   160     9x                      $this->registry->learn(Connector::origin($current->getUri()), $response->getHeaderLine('Alt-Svc'));
    161                         }
    162
+   163   510x                  $next = $hop < $this->redirects ? $this->follow->next($request, $current, $response) : null;
    164
+   165   510x                  if ($next instanceof RequestInterface && !$this->allows($next, $response)) {
+   166     1x                      $next = null;
    167                         }
    168
+   169   507x                  if (!$next instanceof RequestInterface) {
+   170   503x                      return $response;
    171                         }
    172
+   173    15x                  $current = $next;
    174                     }
+   175   644x          };
    176
+   177   644x          return Runner::run($send, 'redirectPolicy, streamFactory, responseFactory or altSvc', "or the request's body ran code that suspended its Fiber outside psr-components/async, so the request could not finish. Make that code wait through psr-components/async (Task::sleep(), Io or a Condition) instead");
    178             }
    179
+   180    20x      private function allows(RequestInterface $next, ResponseInterface $redirect): bool
    181             {
+   182    20x          if (!$this->redirectPolicy instanceof Closure) {
+   183    13x              return true;
    184                 }
    185
+   186     7x          $verdict = ($this->redirectPolicy)($next, $redirect);
    187
+   188     4x          if (!is_bool($verdict)) {
+   189     1x              throw new InvalidOption('redirectPolicy', sprintf('must return true or false; it returned %s. Return true to follow the redirect or false to receive it', get_debug_type($verdict)));
    190                 }
    191
+   192     3x          return $verdict;
    193             }
    194
+   195   644x      private function exchange(RequestInterface $request, Deadline $deadline, ?string $target): ResponseInterface
    196             {
+   197   644x          if ($this->http3 === Http3::Only && strtolower($request->getUri()->getScheme()) !== 'https') {
+   198     1x              throw new RequestError($request, sprintf('HTTP/3 needs https://, but this request is to http://%s. Send it to an https:// URL, or use a client with http3: Http3::Off for plain-http origins', $request->getUri()->getAuthority()));
    199                 }
    200
+   201   643x          $origin = Connector::origin($request->getUri());
+   202   643x          $reused = $this->acquire($request, $origin, $deadline);
+   203   643x          $connection = null;
+   204   643x          $avoid = null;
    205
    206                 try {
+   207   643x              $connection = $reused ?? $this->open($request, $origin, $deadline);
    208
+   209   616x              return $this->over($connection, $request, $deadline, $target, !$reused instanceof Connection);
+   210   222x          } catch (Retryable $retry) {
+   211    25x              if (!($retry->unprocessed ? Safety::resendable($request) : $reused instanceof Connection && self::repeatable($request))) {
+   212     7x                  throw $retry->error;
    213                     }
    214
+   215    18x              $avoid = $retry->unprocessed ? $connection : null;
+   216   197x          } catch (NetworkError $error) {
+   217    72x              if (!$reused instanceof Connection || $reused->shared() || $error->failure !== NetworkFailure::Closed || $reused->received || !self::repeatable($request)) {
+   218    59x                  throw $error;
    219                     }
    220                 }
    221
    222                 try {
+   223    31x              $retried = $this->acquire($request, $origin, $deadline, !$avoid instanceof Connection, $avoid);
    224
+   225    31x              return $this->over($retried ?? $this->open($request, $origin, $deadline), $request, $deadline, $target, !$retried instanceof Connection);
+   226     3x          } catch (Retryable $retry) {
+   227     2x              throw $retry->error;
    228                 }
    229             }
    230
+   231   643x      private function open(RequestInterface $request, string $origin, Deadline $deadline): Connection
    232             {
+   233   643x          $opened = false;
+   234   643x          $failure = null;
    235
    236                 try {
+   237   643x              $registry = $this->registry;
+   238   616x              $connection = match (true) {
+   239   643x                  $this->http3 === Http3::Only => Connector::quic($request->getUri(), $this->tls, $this->connectTimeout, $deadline),
+   240   512x                  $registry instanceof Registry && str_starts_with($origin, 'https://') && $registry->usable($origin) => Race::connect($request->getUri(), $this->tls, $this->connectTimeout, $deadline, $this->http2, static fn() => $registry->broken($origin)),
+   241   504x                  default => Connector::open($request->getUri(), $this->tls, $this->connectTimeout, $deadline, $this->http2),
    242                     };
+   243   616x              $this->pool->opened($connection);
+   244   616x              $opened = true;
+   245    31x          } catch (Failure $failure) {
+   246    29x              throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
    247                 } finally {
+   248   643x              if (!$opened) {
+   249    31x                  $this->pool->failed($origin, $failure);
    250                     }
    251                 }
    252
+   253   616x          return $connection;
    254             }
    255
+   256   643x      private function acquire(RequestInterface $request, string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
    257             {
    258                 try {
+   259   643x              return $this->pool->acquire($origin, $deadline, $fresh, $avoid);
+   260     5x          } catch (Failure $failure) {
+   261     4x              throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
    262                 }
    263             }
    264
+   265   616x      private function over(Connection $connection, RequestInterface $request, Deadline $deadline, ?string $target, bool $opened): ResponseInterface
    266             {
+   267   616x          $answered = false;
+   268   616x          $response = null;
    269
    270                 try {
+   271   616x              $response = $this->exchange->send($request, $connection, $deadline, $target, $answered);
+   272   193x          } catch (Throwable $error) {
+   273   191x              $failed = $error instanceof Retryable && !$error->unprocessed ? $error->error : $error;
    274
+   275   191x              if ($opened && !$answered && $failed instanceof NetworkError && $connection->protocol === '3' && $this->registry instanceof Registry) {
+   276     4x                  $this->registry->broken($connection->origin);
+   277     4x                  $connection->reusable = false;
    278                     }
    279
+   280   191x              throw $error;
    281                 } finally {
    282                     match (true) {
+   283   616x                  $connection->shared() => $this->pool->finished($connection),
+   284   260x                  $response instanceof ResponseInterface => $this->pool->release($connection),
+   285    77x                  default => $this->pool->discard($connection),
    286                     };
    287                 }
    288
+   289   510x          return $response;
    290             }
    291
+   292    22x      private static function repeatable(RequestInterface $request): bool
    293             {
+   294    22x          return in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'], true) && Safety::resendable($request);
    295             }
    296         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
