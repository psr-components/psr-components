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
        $until = $this->openUntil($request);

        if ($until instanceof DateTimeImmutable) {
            throw new CircuitOpen($request, $origin, $until);
        }

        try {
            $response = $this->client->sendRequest($request);
        } catch (NetworkExceptionInterface $error) {
            $this->failed($origin);

            throw $error;
        }

        if (in_array($response->getStatusCode(), [502, 503, 504], true)) {
            $this->failed($origin);
        } else {
            $this->succeeded($origin);
        }

        return $response;
    }

    public function openUntil(RequestInterface $request): ?DateTimeImmutable
    {
        $until = ($this->circuits[Connector::origin($request->getUri())] ?? null)?->until;

        return $until instanceof DateTimeImmutable && $this->clock->now() < $until ? $until : null;
    }

    private function failed(string $origin): void
    {
        $circuit = $this->circuits[$origin] ??= new Circuit();
        ++$circuit->failures;

        if (!$circuit->until instanceof DateTimeImmutable && $circuit->failures < $this->failures) {
            return;
        }

        $circuit->until = Seconds::after($this->clock->now(), $this->cooldown);
        $this->observer->opened($origin, $circuit->until);
    }

    private function succeeded(string $origin): void
    {
        $until = ($this->circuits[$origin] ?? null)?->until;
        unset($this->circuits[$origin]);

        if ($until instanceof DateTimeImmutable) {
            $this->observer->closed($origin);
        }
    }
}
