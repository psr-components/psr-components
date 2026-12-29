<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/** @internal */
final readonly class Reports
{
    public function __construct(private ?LoggerInterface $logger = null, public ?EventDispatcherInterface $events = null) {}

    /** @param array<string, mixed> $context */
    public function notice(string $message, array $context): void
    {
        $this->logger?->notice($message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context): void
    {
        $this->logger?->warning($message, $context);
    }
}
