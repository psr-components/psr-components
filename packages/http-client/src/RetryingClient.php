<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Http\Client\Exceptions\CircuitOpen;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Internal\Observer;
use PsrComponents\Http\Client\Internal\RetryAfter;
use PsrComponents\Http\Client\Internal\Safety;
use PsrComponents\Http\Client\Internal\Seconds;
use PsrComponents\Http\Client\Internal\Wait;
use Random\IntervalBoundary;
use Random\Randomizer;
use Throwable;

final readonly class RetryingClient implements ClientInterface
{
    private float $baseDelay;

    private float $maxDelay;

    private float $maxElapsed;

    private ClockInterface $clock;

    private Observer $observer;

    private Randomizer $random;

    public function __construct(
        private ClientInterface $client,
        private int $retries = 3,
        float $baseDelay = 0.5,
        float $maxDelay = 30,
        float $maxElapsed = 60,
        ?ClockInterface $clock = null,
        ?EventDispatcherInterface $events = null,
        ?LoggerInterface $logger = null,
        ?Randomizer $random = null,
    ) {
        if ($retries < 0) {
            throw new InvalidOption('retries', sprintf('must be 0 or more; got %d. Pass 0 to send each request once', $retries));
        }

        $this->baseDelay = Seconds::positive('baseDelay', $baseDelay, '0.5');
        $this->maxDelay = Seconds::positive('maxDelay', $maxDelay, '30');

        if ($maxDelay < $baseDelay) {
            throw new InvalidOption('maxDelay', sprintf('must be at least baseDelay, %s; got %s. Pass a number of seconds, such as 30', $baseDelay, $maxDelay));
        }

        $this->maxElapsed = Seconds::positive('maxElapsed', $maxElapsed, '60');
        $this->clock = $clock ?? new SystemClock();
        $this->observer = new Observer($events, $logger);
        $this->random = $random ?? new Randomizer();
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $elapsed = 0.0;
        $last = null;

        for ($attempt = 1; ; ++$attempt) {
            $started = hrtime(true);

            try {
                $outcome = $this->client->sendRequest($request);
            } catch (CircuitOpen $open) {
                if ($last === null) {
                    throw $open;
                }

                return self::settle($last);
            } catch (ClientExceptionInterface $error) {
                $outcome = $error;
            }

            $elapsed += floor((float) (hrtime(true) - $started) / 1_000_000.0) / 1_000.0;
            $delay = $attempt <= $this->retries ? $this->delay($request, $outcome, $attempt) : null;

            if ($delay === null || $elapsed + $delay > $this->maxElapsed || $this->refused($request, $delay) || !self::rewound($request)) {
                return self::settle($outcome);
            }

            $this->observer->retrying($request, $attempt + 1, $delay, $outcome);
            Wait::for($this->clock, $delay);
            $elapsed += $delay;
            $last = $outcome;
        }
    }

    private function refused(RequestInterface $request, float $delay): bool
    {
        $until = $this->client instanceof CircuitBreakingClient ? $this->client->openUntil($request) : null;

        return $until instanceof DateTimeImmutable && $until > Seconds::after($this->clock->now(), $delay);
    }

    private function delay(RequestInterface $request, ResponseInterface|ClientExceptionInterface $outcome, int $attempt): ?float
    {
        if (!$this->retryable($request, $outcome) || !Safety::resendable($request)) {
            return null;
        }

        $asked = $outcome instanceof ResponseInterface ? RetryAfter::seconds($outcome, $this->clock) : null;

        if ($asked !== null) {
            return $asked <= $this->maxDelay ? $asked : null;
        }

        return $this->random->getFloat(0.0, min($this->maxDelay, $this->baseDelay * 2.0 ** ($attempt - 1)), IntervalBoundary::ClosedClosed);
    }

    private function retryable(RequestInterface $request, ResponseInterface|ClientExceptionInterface $outcome): bool
    {
        if ($outcome instanceof ResponseInterface) {
            $status = $outcome->getStatusCode();

            return $status === 429 || (in_array($status, [502, 503, 504], true) && Safety::repeatable($request));
        }

        if (!$outcome instanceof NetworkExceptionInterface) {
            return false;
        }

        return ($outcome instanceof NetworkError && !$outcome->sent) || Safety::repeatable($request);
    }

    private static function rewound(RequestInterface $request): bool
    {
        $body = $request->getBody();

        try {
            if ($body->isSeekable()) {
                $body->rewind();
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private static function settle(ResponseInterface|ClientExceptionInterface $outcome): ResponseInterface
    {
        if ($outcome instanceof ClientExceptionInterface) {
            throw $outcome;
        }

        return $outcome;
    }
}
