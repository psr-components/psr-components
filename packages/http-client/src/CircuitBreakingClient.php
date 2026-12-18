<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Http\Client\Exceptions\CircuitOpen;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Internal\Circuit;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Observer;
use PsrComponents\Http\Client\Internal\Seconds;

final class CircuitBreakingClient implements ClientInterface
{
    private readonly float $cooldown;

    private readonly ClockInterface $clock;

    private readonly Observer $observer;

    /** @var array<string, Circuit> */
    private array $circuits = [];

    public function __construct(
        private readonly ClientInterface $client,
        private readonly int $failures = 5,
        float $cooldown = 30,
        ?ClockInterface $clock = null,
        ?EventDispatcherInterface $events = null,
        ?LoggerInterface $logger = null,
    ) {
        if ($failures < 1) {
            throw new InvalidOption('failures', sprintf('must be 1 or more; got %d. Pass how many failures in a row open the circuit, such as 5', $failures));
        }

        $this->cooldown = Seconds::positive('cooldown', $cooldown, '30');
        $this->clock = $clock ?? new SystemClock();
        $this->observer = new Observer($events, $logger);
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $origin = Connector::origin($request->getUri());
        $circuit = $this->circuits[$origin] ??= new Circuit();
        $now = $this->clock->now();

        if ($circuit->trial instanceof DateTimeImmutable) {
            throw new CircuitOpen($request, $origin, $circuit->trial, trial: true);
        }

        if ($circuit->until instanceof DateTimeImmutable && $now < $circuit->until) {
            throw new CircuitOpen($request, $origin, $circuit->until);
        }

        $trial = $circuit->until instanceof DateTimeImmutable;

        if ($trial) {
            $circuit->trial = $now;
            ++$circuit->generation;
        }

        $generation = $circuit->generation;
        ++$circuit->inFlight;

        try {
            $response = $this->client->sendRequest($request);
        } catch (NetworkExceptionInterface $error) {
            $this->failed($origin, $circuit, $generation);

            throw $error;
        } finally {
            --$circuit->inFlight;

            if ($trial && $circuit->generation === $generation) {
                $circuit->trial = null;
            }

            $this->prune($origin, $circuit);
        }

        if (in_array($response->getStatusCode(), [502, 503, 504], true)) {
            $this->failed($origin, $circuit, $generation);
        } else {
            $this->succeeded($origin, $circuit, $generation);
        }

        return $response;
    }

    public function openUntil(RequestInterface $request): ?DateTimeImmutable
    {
        $circuit = $this->circuits[Connector::origin($request->getUri())] ?? null;

        if ($circuit?->trial instanceof DateTimeImmutable) {
            return $circuit->trial;
        }

        $until = $circuit?->until;

        return $until instanceof DateTimeImmutable && $this->clock->now() < $until ? $until : null;
    }

    private function failed(string $origin, Circuit $circuit, int $generation): void
    {
        if ($generation !== $circuit->generation) {
            return;
        }

        $this->circuits[$origin] = $circuit;
        ++$circuit->failures;

        if (!$circuit->until instanceof DateTimeImmutable && $circuit->failures < $this->failures) {
            return;
        }

        $circuit->until = Seconds::after($this->clock->now(), $this->cooldown);
        $circuit->trial = null;
        ++$circuit->generation;
        $this->observer->opened($origin, $circuit->until);
    }

    private function succeeded(string $origin, Circuit $circuit, int $generation): void
    {
        if ($generation !== $circuit->generation) {
            return;
        }

        $closed = $circuit->until instanceof DateTimeImmutable;
        $circuit->failures = 0;
        $circuit->until = null;

        if ($closed) {
            ++$circuit->generation;
            $this->observer->closed($origin);
        }

        $this->prune($origin, $circuit);
    }

    private function prune(string $origin, Circuit $circuit): void
    {
        if ($circuit->inFlight === 0 && $circuit->failures === 0 && !$circuit->until instanceof DateTimeImmutable && ($this->circuits[$origin] ?? null) === $circuit) {
            unset($this->circuits[$origin]);
        }
    }
}
