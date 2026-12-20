<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use DateTimeImmutable;
use DateTimeInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use PsrComponents\Http\Client\Events\CircuitClosed;
use PsrComponents\Http\Client\Events\CircuitOpened;
use PsrComponents\Http\Client\Events\RequestFailed;
use PsrComponents\Http\Client\Events\RequestSending;
use PsrComponents\Http\Client\Events\ResponseReceived;
use PsrComponents\Http\Client\Events\RetryScheduled;

/**
 * @internal
 */
final readonly class Observer
{
    /** @param list<string> $redact */
    public function __construct(
        private ?EventDispatcherInterface $dispatcher,
        private ?LoggerInterface $logger,
        private array $redact = [],
    ) {}

    public function sending(RequestInterface $request): void
    {
        $this->dispatcher?->dispatch(new RequestSending($request));
        $this->logger?->debug('Sending {method} {uri}', [...$this->about($request), 'headers' => Redaction::headers($request->getHeaders(), $this->redact)]);
    }

    public function received(RequestInterface $request, ResponseInterface $response, float $seconds): void
    {
        $this->dispatcher?->dispatch(new ResponseReceived($request, $response, $seconds));
        $this->logger?->log(
            $response->getStatusCode() >= 500 ? LogLevel::WARNING : LogLevel::INFO,
            '{method} {uri} returned {status} in {seconds}s',
            [...$this->about($request), 'status' => $response->getStatusCode(), 'seconds' => round($seconds, 3)],
        );
    }

    public function failed(RequestInterface $request, ClientExceptionInterface $error, float $seconds): void
    {
        $this->dispatcher?->dispatch(new RequestFailed($request, $error, $seconds));
        $this->logger?->warning('{method} {uri} failed after {seconds}s: {error}', [...$this->about($request), 'seconds' => round($seconds, 3), 'error' => self::describe($error)]);
    }

    public function retrying(RequestInterface $request, int $attempt, float $delay, ResponseInterface|ClientExceptionInterface $cause): void
    {
        $this->dispatcher?->dispatch(new RetryScheduled($request, $attempt, $delay, $cause));
        $this->logger?->info('Retrying {method} {uri} in {delay}s, attempt {attempt}, after {reason}', [
            ...$this->about($request),
            'attempt' => $attempt,
            'delay' => round($delay, 3),
            'reason' => $cause instanceof ResponseInterface ? 'status ' . $cause->getStatusCode() : self::describe($cause),
        ]);
    }

    public function opened(string $origin, DateTimeImmutable $until): void
    {
        $this->dispatcher?->dispatch(new CircuitOpened($origin, $until));
        $this->logger?->warning('The circuit for {origin} opened until {until} after repeated failures', ['origin' => $origin, 'until' => $until->format(DateTimeInterface::RFC3339)]);
    }

    public function closed(string $origin): void
    {
        $this->dispatcher?->dispatch(new CircuitClosed($origin));
        $this->logger?->info('The circuit for {origin} closed', ['origin' => $origin]);
    }

    private static function describe(ClientExceptionInterface $error): string
    {
        return str_starts_with($error::class, 'PsrComponents\\Http\\Client\\')
            ? $error->getMessage()
            : get_debug_type($error) . '; its message is not logged because it may hold credentials';
    }

    /** @return array{method: string, uri: string} */
    private function about(RequestInterface $request): array
    {
        return ['method' => $request->getMethod(), 'uri' => Redaction::uri($request->getUri())];
    }
}
