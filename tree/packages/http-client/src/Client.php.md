[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-client](../README.md) / [src](README.md) / `Client.php`

# `packages/http-client/src/Client.php`

**100.0%** of lines covered: 105 of 105.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Client.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
     19         use PsrComponents\Dns\ResolverInterface;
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
     31         use PsrComponents\Http\Client\Internal\Io\Pool;
     32         use PsrComponents\Http\Client\Internal\Io\Race;
     33         use PsrComponents\Http\Client\Internal\Io\Resolvers;
     34         use PsrComponents\Http\Client\Internal\Options;
     35         use PsrComponents\Http\Client\Internal\Redirects;
     36         use PsrComponents\Http\Client\Internal\RequestValidator;
     37         use PsrComponents\Http\Client\Internal\Retryable;
     38         use PsrComponents\Http\Client\Internal\Runner;
     39         use PsrComponents\Http\Client\Internal\Safety;
     40         use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
     41         use PsrComponents\Http\Factory\HttpFactory;
     42         use Random\Randomizer;
     43         use Throwable;
     44
     45         final readonly class Client implements ClientInterface
     46         {
     47             private Exchange $exchange;
     48
     49             private Pool $pool;
     50
     51             private Redirects $follow;
     52
     53             private ?Registry $registry;
     54
     55             private ResolverInterface $resolver;
     56
     57             /** @param list<string> $credentialHeaders */
+    58   703x      public function __construct(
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
     73                 ?ResolverInterface $resolver = null,
     74             ) {
+    75   703x          if (!is_finite($timeout)) {
+    76     2x              throw new InvalidOption('timeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 30', var_export($timeout, true)));
     77                 }
     78
+    79   701x          if ($timeout <= 0) {
+    80     2x              throw new InvalidOption('timeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 30', $timeout));
     81                 }
     82
+    83   699x          if (!is_finite($connectTimeout)) {
+    84     1x              throw new InvalidOption('connectTimeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 10', var_export($connectTimeout, true)));
     85                 }
     86
+    87   698x          if ($connectTimeout <= 0) {
+    88     1x              throw new InvalidOption('connectTimeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 10', $connectTimeout));
     89                 }
     90
+    91   697x          if ($redirects < 0) {
+    92     1x              throw new InvalidOption('redirects', sprintf('must be 0 or more; got %d. Pass 0 to return redirects instead of following them', $redirects));
     93                 }
     94
+    95   696x          if ($maxBodySize !== null && $maxBodySize < 0) {
+    96     1x              throw new InvalidOption('maxBodySize', sprintf('must be 0 or more; got %d. Pass null for no limit', $maxBodySize));
     97                 }
     98
+    99   695x          if ($maxCompressionRatio !== null && $maxCompressionRatio < 1) {
+   100     1x              throw new InvalidOption('maxCompressionRatio', sprintf('must be 1 or more; got %d. Pass null for no limit', $maxCompressionRatio));
    101                 }
    102
+   103   694x          if ($connectionsPerOrigin < 1) {
+   104     1x              throw new InvalidOption('connectionsPerOrigin', sprintf('must be 1 or more; got %d. Pass how many connections one origin may have open, such as 6', $connectionsPerOrigin));
    105                 }
    106
+   107   693x          $problem = $http3 === Http3::Off ? null : Requirements::problem($tls, Capabilities::detect(), PHP_OS_FAMILY, ini_get(...));
    108
+   109   693x          if ($problem !== null && $http3 === Http3::Only) {
+   110     2x              throw new InvalidOption('http3', $problem);
    111                 }
    112
+   113   693x          $credentials = Options::credentialHeaders($credentialHeaders);
+   114   690x          $this->exchange = new Exchange($responseFactory, $streamFactory, extension_loaded('zlib'), $maxBodySize, $maxCompressionRatio, $credentials);
+   115   690x          $this->follow = new Redirects($streamFactory, $credentials);
+   116   690x          $this->registry = $http3 === Http3::Negotiate && $problem === null ? new Registry($altSvc) : null;
+   117   690x          $this->resolver = $resolver ?? Resolvers::shared();
+   118   690x          $this->pool = new Pool(perOrigin: $connectionsPerOrigin, http2: $http2, credentials: $credentials, http3: $http3 === Http3::Negotiate && $problem !== null ? Http3::Off : $http3);
    119             }
    120
    121             /** @param list<string> $redact */
+   122   181x      public static function resilient(
    123                 ?ClientInterface $client = null,
    124                 int $retries = 3,
    125                 float $maxElapsed = 60,
    126                 bool $circuitBreaker = false,
    127                 ClockInterface $clock = new SystemClock(),
    128                 ?EventDispatcherInterface $dispatcher = null,
    129                 ?LoggerInterface $logger = null,
    130                 array $redact = [],
    131                 Randomizer $randomizer = new Randomizer(),
    132             ): ClientInterface {
+   133   181x          $redact = Options::redact($redact);
+   134   180x          $stack = $client ?? new self();
    135
+   136   180x          if ($dispatcher instanceof EventDispatcherInterface || $logger instanceof LoggerInterface) {
+   137   174x              $stack = new ObservedClient($stack, $dispatcher, $logger, $redact);
    138                 }
    139
+   140   180x          if ($circuitBreaker) {
+   141   173x              $stack = new CircuitBreakingClient($stack, clock: $clock, dispatcher: $dispatcher, logger: $logger);
    142                 }
    143
+   144   180x          return new RetryingClient($stack, $retries, maxElapsed: $maxElapsed, clock: $clock, dispatcher: $dispatcher, logger: $logger, randomizer: $randomizer);
    145             }
    146
    147             /** @param iterable<array-key, RequestInterface> $requests */
+   148    94x      public static function concurrently(ClientInterface $client, iterable $requests, int $limit = 10): Responses
    149             {
+   150    94x          return Batch::send($client, $requests, $limit);
    151             }
    152
    153             #[Override]
+   154   685x      public function sendRequest(RequestInterface $request): ResponseInterface
    155             {
+   156   685x          $target = RequestValidator::check($request);
+   157   657x          $deadline = Deadline::in($this->timeout);
    158
+   159   657x          $send = function () use ($request, $target, $deadline): ResponseInterface {
+   160   657x              $current = $request;
    161
+   162   657x              for ($hop = 0; ; ++$hop) {
+   163   657x                  $response = $this->exchange($current, $deadline, $hop === 0 ? $target : null);
    164
+   165   514x                  if ($this->registry instanceof Registry && $response->hasHeader('Alt-Svc')) {
+   166     9x                      $this->registry->learn(Connector::origin($current->getUri()), $response->getHeaderLine('Alt-Svc'));
    167                         }
    168
+   169   514x                  $next = $hop < $this->redirects ? $this->follow->next($request, $current, $response) : null;
    170
+   171   514x                  if ($next instanceof RequestInterface && !$this->allows($next, $response)) {
+   172     1x                      $next = null;
    173                         }
    174
+   175   511x                  if (!$next instanceof RequestInterface) {
+   176   506x                      return $response;
    177                         }
    178
+   179    16x                  $current = $next;
    180                     }
+   181   657x          };
    182
+   183   657x          return Runner::run($send, 'redirectPolicy, streamFactory, responseFactory or altSvc', "or the request's body ran code that suspended its Fiber outside psr-components/async, so the request could not finish. Make that code wait through psr-components/async (Task::sleep(), Io or a Condition) instead");
    184             }
    185
+   186    21x      private function allows(RequestInterface $next, ResponseInterface $redirect): bool
    187             {
+   188    21x          if (!$this->redirectPolicy instanceof Closure) {
+   189    14x              return true;
    190                 }
    191
+   192     7x          $verdict = ($this->redirectPolicy)($next, $redirect);
    193
+   194     4x          if (!is_bool($verdict)) {
+   195     1x              throw new InvalidOption('redirectPolicy', sprintf('must return true or false; it returned %s. Return true to follow the redirect or false to receive it', get_debug_type($verdict)));
    196                 }
    197
+   198     3x          return $verdict;
    199             }
    200
+   201   657x      private function exchange(RequestInterface $request, Deadline $deadline, ?string $target): ResponseInterface
    202             {
+   203   657x          if ($this->http3 === Http3::Only && strtolower($request->getUri()->getScheme()) !== 'https') {
+   204     1x              throw new RequestError($request, sprintf('HTTP/3 needs https://, but this request is to http://%s. Send it to an https:// URL, or use a client with http3: Http3::Off for plain-http origins', $request->getUri()->getAuthority()));
    205                 }
    206
+   207   656x          $origin = Connector::origin($request->getUri());
+   208   656x          $reused = $this->acquire($request, $origin, $deadline);
+   209   656x          $connection = null;
+   210   656x          $avoid = null;
    211
    212                 try {
+   213   656x              $connection = $reused ?? $this->open($request, $origin, $deadline);
    214
+   215   622x              return $this->over($connection, $request, $deadline, $target, !$reused instanceof Connection);
+   216   232x          } catch (Retryable $retry) {
+   217    24x              if (!($retry->unprocessed ? Safety::resendable($request) : $reused instanceof Connection && self::repeatable($request))) {
+   218     7x                  throw $retry->error;
    219                     }
    220
+   221    17x              $avoid = $retry->unprocessed ? $connection : null;
+   222   208x          } catch (NetworkError $error) {
+   223    83x              if (!$reused instanceof Connection || $reused->shared() || $error->failure !== NetworkFailure::Closed || $reused->received || !self::repeatable($request)) {
+   224    70x                  throw $error;
    225                     }
    226                 }
    227
    228                 try {
+   229    30x              $retried = $this->acquire($request, $origin, $deadline, !$avoid instanceof Connection, $avoid);
    230
+   231    30x              return $this->over($retried ?? $this->open($request, $origin, $deadline), $request, $deadline, $target, !$retried instanceof Connection);
+   232     3x          } catch (Retryable $retry) {
+   233     2x              throw $retry->error;
    234                 }
    235             }
    236
+   237   656x      private function open(RequestInterface $request, string $origin, Deadline $deadline): Connection
    238             {
+   239   656x          $opened = false;
+   240   656x          $failure = null;
    241
    242                 try {
+   243   656x              $registry = $this->registry;
+   244   622x              $connection = match (true) {
+   245   656x                  $this->http3 === Http3::Only => Connector::quic($request->getUri(), $this->tls, $this->resolver, $this->connectTimeout, $deadline),
+   246   524x                  $registry instanceof Registry && str_starts_with($origin, 'https://') && $registry->usable($origin) => Race::connect($request->getUri(), $this->tls, $this->resolver, $this->connectTimeout, $deadline, $this->http2, static fn() => $registry->broken($origin)),
+   247   515x                  default => Connector::open($request->getUri(), $this->tls, $this->resolver, $this->connectTimeout, $deadline, $this->http2),
    248                     };
+   249   622x              $this->pool->opened($connection);
+   250   622x              $opened = true;
+   251    40x          } catch (Failure $failure) {
+   252    38x              throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
    253                 } finally {
+   254   656x              if (!$opened) {
+   255    40x                  $this->pool->failed($origin, $failure);
    256                     }
    257                 }
    258
+   259   622x          return $connection;
    260             }
    261
+   262   656x      private function acquire(RequestInterface $request, string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
    263             {
    264                 try {
+   265   656x              return $this->pool->acquire($origin, $deadline, $fresh, $avoid);
+   266     5x          } catch (Failure $failure) {
+   267     4x              throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
    268                 }
    269             }
    270
+   271   622x      private function over(Connection $connection, RequestInterface $request, Deadline $deadline, ?string $target, bool $opened): ResponseInterface
    272             {
+   273   622x          $answered = false;
+   274   622x          $response = null;
    275
    276                 try {
+   277   622x              $response = $this->exchange->send($request, $connection, $deadline, $target, $answered);
+   278   194x          } catch (Throwable $error) {
+   279   192x              $failed = $error instanceof Retryable && !$error->unprocessed ? $error->error : $error;
    280
+   281   192x              if ($opened && !$answered && $failed instanceof NetworkError && $connection->protocol === '3' && $this->registry instanceof Registry) {
+   282     4x                  $this->registry->broken($connection->origin);
+   283     4x                  $connection->reusable = false;
    284                     }
    285
+   286   192x              throw $error;
    287                 } finally {
    288                     match (true) {
+   289   622x                  $connection->shared() => $this->pool->finished($connection),
+   290   266x                  $response instanceof ResponseInterface => $this->pool->release($connection),
+   291    79x                  default => $this->pool->discard($connection),
    292                     };
    293                 }
    294
+   295   514x          return $response;
    296             }
    297
+   298    21x      private static function repeatable(RequestInterface $request): bool
    299             {
+   300    21x          return in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'], true) && Safety::resendable($request);
    301             }
    302         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
