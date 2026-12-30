<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use PsrComponents\Dns\Events\QuestionAnswered;
use PsrComponents\Dns\Events\QuestionFailed;
use PsrComponents\Dns\Source;
use Throwable;

/** @internal */
final readonly class Reports
{
    public function __construct(private ?LoggerInterface $logger = null, private ?EventDispatcherInterface $events = null) {}

    public function question(Outcome $outcome): void
    {
        $source = $outcome->source;

        if (!$source instanceof Source || (!$this->events instanceof EventDispatcherInterface && !$this->logger instanceof LoggerInterface)) {
            return;
        }

        $context = ['name' => $outcome->name, 'type' => $outcome->type, 'source' => $source->value, 'server' => $outcome->server, 'seconds' => $outcome->seconds];
        $failure = $outcome->failure;

        if ($failure instanceof Throwable) {
            $this->events?->dispatch(new QuestionFailed($outcome->name, $outcome->type, $source, $outcome->server, $outcome->seconds, $failure));
            $this->logger?->debug('{source} failed to answer {name} (type {type}) after {seconds} seconds.', [...$context, 'exception' => $failure]);

            return;
        }

        $this->events?->dispatch(new QuestionAnswered($outcome->name, $outcome->type, $source, $outcome->server, $outcome->seconds, $outcome->records, $outcome->exists));
        $this->logger?->debug('{source} answered {name} (type {type}) with {records} records in {seconds} seconds.', [...$context, 'records' => \count($outcome->records), 'exists' => $outcome->exists]);
    }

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
