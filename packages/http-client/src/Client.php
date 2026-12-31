<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

use Closure;
use Override;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Internal\AltSvc\Registry;
use PsrComponents\Http\Client\Internal\Batch;
use PsrComponents\Http\Client\Internal\Exchange;
use PsrComponents\Http\Client\Internal\Http3\Requirements;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Pool;
use PsrComponents\Http\Client\Internal\Io\Race;
use PsrComponents\Http\Client\Internal\Io\Resolvers;
use PsrComponents\Http\Client\Internal\Options;
use PsrComponents\Http\Client\Internal\Redirects;
use PsrComponents\Http\Client\Internal\RequestValidator;
use PsrComponents\Http\Client\Internal\Retryable;
use PsrComponents\Http\Client\Internal\Runner;
use PsrComponents\Http\Client\Internal\Safety;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Factory\HttpFactory;
use Random\Randomizer;
use Throwable;

final readonly class Client implements ClientInterface
{
    private Exchange $exchange;

    private Pool $pool;

    private Redirects $follow;

    private ?Registry $registry;

    private ResolverInterface $resolver;

    /** @param list<string> $credentialHeaders */
    public function __construct(
        private float $connectTimeout = 10,
        private float $timeout = 30,
        private int $redirects = 5,
        private Tls $tls = new Tls(),
        ResponseFactoryInterface $responseFactory = new HttpFactory(),
        StreamFactoryInterface $streamFactory = new HttpFactory(),
        ?int $maxBodySize = null,
        ?int $maxCompressionRatio = 100,
        private ?Closure $redirectPolicy = null,
        int $connectionsPerOrigin = 6,
        private Http2 $http2 = Http2::Negotiate,
        array $credentialHeaders = [],
        private Http3 $http3 = Http3::Off,
        ?CacheInterface $altSvc = null,
        ?ResolverInterface $resolver = null,
    ) {
        if (!is_finite($timeout)) {
            throw new InvalidOption('timeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 30', var_export($timeout, true)));
        }

        if ($timeout <= 0) {
            throw new InvalidOption('timeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 30', $timeout));
        }

        if (!is_finite($connectTimeout)) {
            throw new InvalidOption('connectTimeout', sprintf('must be a finite number of seconds; got %s. Pass a number of seconds, such as 10', var_export($connectTimeout, true)));
        }

        if ($connectTimeout <= 0) {
            throw new InvalidOption('connectTimeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 10', $connectTimeout));
        }

        if ($redirects < 0) {
            throw new InvalidOption('redirects', sprintf('must be 0 or more; got %d. Pass 0 to return redirects instead of following them', $redirects));
        }

        if ($maxBodySize !== null && $maxBodySize < 0) {
            throw new InvalidOption('maxBodySize', sprintf('must be 0 or more; got %d. Pass null for no limit', $maxBodySize));
        }

        if ($maxCompressionRatio !== null && $maxCompressionRatio < 1) {
            throw new InvalidOption('maxCompressionRatio', sprintf('must be 1 or more; got %d. Pass null for no limit', $maxCompressionRatio));
        }

        if ($connectionsPerOrigin < 1) {
            throw new InvalidOption('connectionsPerOrigin', sprintf('must be 1 or more; got %d. Pass how many connections one origin may have open, such as 6', $connectionsPerOrigin));
        }

        $problem = $http3 === Http3::Off ? null : Requirements::problem($tls, Capabilities::detect(), PHP_OS_FAMILY, ini_get(...));

        if ($problem !== null && $http3 === Http3::Only) {
            throw new InvalidOption('http3', $problem);
        }

        $credentials = Options::credentialHeaders($credentialHeaders);
        $this->exchange = new Exchange($responseFactory, $streamFactory, extension_loaded('zlib'), $maxBodySize, $maxCompressionRatio, $credentials);
        $this->follow = new Redirects($streamFactory, $credentials);
        $this->registry = $http3 === Http3::Negotiate && $problem === null ? new Registry($altSvc) : null;
        $this->resolver = $resolver ?? Resolvers::shared();
        $this->pool = new Pool(perOrigin: $connectionsPerOrigin, http2: $http2, credentials: $credentials, http3: $http3 === Http3::Negotiate && $problem !== null ? Http3::Off : $http3);
    }

    /** @param list<string> $redact */
    public static function resilient(
        ?ClientInterface $client = null,
        int $retries = 3,
        float $maxElapsed = 60,
        bool $circuitBreaker = false,
        ClockInterface $clock = new SystemClock(),
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        array $redact = [],
        Randomizer $randomizer = new Randomizer(),
    ): ClientInterface {
        $redact = Options::redact($redact);
        $stack = $client ?? new self();

        if ($dispatcher instanceof EventDispatcherInterface || $logger instanceof LoggerInterface) {
            $stack = new ObservedClient($stack, $dispatcher, $logger, $redact);
        }

        if ($circuitBreaker) {
            $stack = new CircuitBreakingClient($stack, clock: $clock, dispatcher: $dispatcher, logger: $logger);
        }

        return new RetryingClient($stack, $retries, maxElapsed: $maxElapsed, clock: $clock, dispatcher: $dispatcher, logger: $logger, randomizer: $randomizer);
    }

    /** @param iterable<array-key, RequestInterface> $requests */
    public static function concurrently(ClientInterface $client, iterable $requests, int $limit = 10): Responses
    {
        return Batch::send($client, $requests, $limit);
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $target = RequestValidator::check($request);
        $deadline = Deadline::in($this->timeout);

        $send = function () use ($request, $target, $deadline): ResponseInterface {
            $current = $request;

            for ($hop = 0; ; ++$hop) {
                $response = $this->exchange($current, $deadline, $hop === 0 ? $target : null);

                if ($this->registry instanceof Registry && $response->hasHeader('Alt-Svc')) {
                    $this->registry->learn(Connector::origin($current->getUri()), $response->getHeaderLine('Alt-Svc'));
                }

                $next = $hop < $this->redirects ? $this->follow->next($request, $current, $response) : null;

                if ($next instanceof RequestInterface && !$this->allows($next, $response)) {
                    $next = null;
                }

                if (!$next instanceof RequestInterface) {
                    return $response;
                }

                $current = $next;
            }
        };

        return Runner::run($send, 'redirectPolicy, streamFactory, responseFactory or altSvc', "or the request's body ran code that suspended its Fiber outside psr-components/async, so the request could not finish. Make that code wait through psr-components/async (Task::sleep(), Io or a Condition) instead");
    }

    private function allows(RequestInterface $next, ResponseInterface $redirect): bool
    {
        if (!$this->redirectPolicy instanceof Closure) {
            return true;
        }

        $verdict = ($this->redirectPolicy)($next, $redirect);

        if (!is_bool($verdict)) {
            throw new InvalidOption('redirectPolicy', sprintf('must return true or false; it returned %s. Return true to follow the redirect or false to receive it', get_debug_type($verdict)));
        }

        return $verdict;
    }

    private function exchange(RequestInterface $request, Deadline $deadline, ?string $target): ResponseInterface
    {
        if ($this->http3 === Http3::Only && strtolower($request->getUri()->getScheme()) !== 'https') {
            throw new RequestError($request, sprintf('HTTP/3 needs https://, but this request is to http://%s. Send it to an https:// URL, or use a client with http3: Http3::Off for plain-http origins', $request->getUri()->getAuthority()));
        }

        $origin = Connector::origin($request->getUri());
        $reused = $this->acquire($request, $origin, $deadline);
        $connection = null;
        $avoid = null;

        try {
            $connection = $reused ?? $this->open($request, $origin, $deadline);

            return $this->over($connection, $request, $deadline, $target, !$reused instanceof Connection);
        } catch (Retryable $retry) {
            if (!($retry->unprocessed ? Safety::resendable($request) : $reused instanceof Connection && self::repeatable($request))) {
                throw $retry->error;
            }

            $avoid = $retry->unprocessed ? $connection : null;
        } catch (NetworkError $error) {
            if (!$reused instanceof Connection || $reused->shared() || $error->failure !== NetworkFailure::Closed || $reused->received || !self::repeatable($request)) {
                throw $error;
            }
        }

        try {
            $retried = $this->acquire($request, $origin, $deadline, !$avoid instanceof Connection, $avoid);

            return $this->over($retried ?? $this->open($request, $origin, $deadline), $request, $deadline, $target, !$retried instanceof Connection);
        } catch (Retryable $retry) {
            throw $retry->error;
        }
    }

    private function open(RequestInterface $request, string $origin, Deadline $deadline): Connection
    {
        $opened = false;
        $failure = null;

        try {
            $registry = $this->registry;
            $connection = match (true) {
                $this->http3 === Http3::Only => Connector::quic($request->getUri(), $this->tls, $this->resolver, $this->connectTimeout, $deadline),
                $registry instanceof Registry && str_starts_with($origin, 'https://') && $registry->usable($origin) => Race::connect($request->getUri(), $this->tls, $this->resolver, $this->connectTimeout, $deadline, $this->http2, static fn() => $registry->broken($origin)),
                default => Connector::open($request->getUri(), $this->tls, $this->resolver, $this->connectTimeout, $deadline, $this->http2),
            };
            $this->pool->opened($connection);
            $opened = true;
        } catch (Failure $failure) {
            throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
        } finally {
            if (!$opened) {
                $this->pool->failed($origin, $failure);
            }
        }

        return $connection;
    }

    private function acquire(RequestInterface $request, string $origin, Deadline $deadline, bool $fresh = false, ?Connection $avoid = null): ?Connection
    {
        try {
            return $this->pool->acquire($origin, $deadline, $fresh, $avoid);
        } catch (Failure $failure) {
            throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
        }
    }

    private function over(Connection $connection, RequestInterface $request, Deadline $deadline, ?string $target, bool $opened): ResponseInterface
    {
        $answered = false;
        $response = null;

        try {
            $response = $this->exchange->send($request, $connection, $deadline, $target, $answered);
        } catch (Throwable $error) {
            $failed = $error instanceof Retryable && !$error->unprocessed ? $error->error : $error;

            if ($opened && !$answered && $failed instanceof NetworkError && $connection->protocol === '3' && $this->registry instanceof Registry) {
                $this->registry->broken($connection->origin);
                $connection->reusable = false;
            }

            throw $error;
        } finally {
            match (true) {
                $connection->shared() => $this->pool->finished($connection),
                $response instanceof ResponseInterface => $this->pool->release($connection),
                default => $this->pool->discard($connection),
            };
        }

        return $response;
    }

    private static function repeatable(RequestInterface $request): bool
    {
        return in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'], true) && Safety::resendable($request);
    }
}
