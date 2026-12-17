<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use Fiber;
use LogicException;
use PsrComponents\Http\Client\NetworkFailure;

final class Loop
{
    /** @var array<int, array{resource, bool, Deadline, Closure(bool): void}> */
    private array $waiting = [];

    public function __construct(private readonly Poller $poller = new SelectPoller()) {}

    /**
     * @template T
     * @param Closure(): T $task
     * @return T
     */
    public function run(Closure $task): mixed
    {
        $fiber = new Fiber($task);
        $fiber->start();

        while (!$fiber->isTerminated()) {
            $this->tick();
        }

        /** @var T $result */
        $result = $fiber->getReturn();

        return $result;
    }

    /** @param resource $socket */
    public function readable($socket, Deadline $deadline): void
    {
        $this->suspend($socket, false, $deadline);
    }

    /** @param resource $socket */
    public function writable($socket, Deadline $deadline): void
    {
        $this->suspend($socket, true, $deadline);
    }

    /** @param resource $socket */
    private function suspend($socket, bool $write, Deadline $deadline): void
    {
        $fiber = Fiber::getCurrent() ?? throw new LogicException('Loop::suspend() runs only inside Loop::run().');
        $this->waiting[spl_object_id($fiber)] = [$socket, $write, $deadline, static function (bool $ready) use ($fiber): void {
            $fiber->resume($ready);
        }];

        if (Fiber::suspend() !== true) {
            throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
        }
    }

    private function tick(): void
    {
        $read = [];
        $write = [];
        $timeout = null;

        foreach ($this->waiting as [$socket, $forWrite, $deadline]) {
            $forWrite ? $write[] = $socket : $read[] = $socket;
            $timeout = min($timeout ?? PHP_FLOAT_MAX, $deadline->remaining());
        }

        [$readable, $writable] = $this->poller->wait($read, $write, $timeout);

        foreach ($this->waiting as $id => [$socket, $forWrite, $deadline, $resume]) {
            $ready = in_array($socket, $forWrite ? $writable : $readable, true);

            if ($ready || $deadline->passed()) {
                unset($this->waiting[$id]);
                $resume($ready);
            }
        }
    }
}
