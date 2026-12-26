<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use Closure;
use PsrComponents\Async\Internal\Frame;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Strand;

final readonly class Scope
{
    /** @internal */
    public function __construct(private Frame $frame) {}

    /**
     * @template T
     * @param Closure(Scope): T $body
     * @return T
     */
    public static function open(Closure $body, float|int|null $timeout = null): mixed
    {
        $nanoseconds = $timeout === null ? null : Options::nanoseconds('timeout', $timeout);
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): mixed => self::open($body, $timeout));
        }

        $frame = new Frame($strand->loop, $strand, $nanoseconds, false);

        /** @var T */
        return $frame->run($body, new self($frame));
    }

    /**
     * @template T
     * @param Closure(Scope): T $body
     * @return T
     */
    public static function shield(Closure $body, float|int $timeout): mixed
    {
        $nanoseconds = Options::nanoseconds('timeout', $timeout);
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): mixed => self::shield($body, $timeout));
        }

        $frame = new Frame($strand->loop, $strand, $nanoseconds, true);

        /** @var T */
        return $frame->run($body, new self($frame));
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return Task<T>
     */
    public function spawn(Closure $work): Task
    {
        return new Task($this->frame->spawn($work));
    }

    public function cancel(): void
    {
        $this->frame->cancelChildren();
    }
}
