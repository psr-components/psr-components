<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use Closure;
use PsrComponents\Async\Internal\Frame;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Strand;
use Throwable;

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
     * @template K of array-key
     * @template T
     * @param iterable<K, Closure(): T> $work
     * @param ?positive-int $limit
     * @return array<K, T>
     */
    public static function all(iterable $work, ?int $limit = null): array
    {
        Options::limit($limit);
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): array => self::all($work, $limit));
        }

        $frame = new Frame($strand->loop, $strand, null, false);

        /** @var array<K, Strand> $strands */
        $strands = $frame->run(static fn(): array => $frame->gather($work, $limit), new self($frame));
        $values = [];

        foreach ($strands as $key => $child) {
            if ($child->error instanceof Throwable) {
                throw $child->error;
            }

            /** @var T $value */
            $value = $child->result;
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * @template T
     * @param iterable<Closure(): T> $work
     * @return T
     */
    public static function race(iterable $work): mixed
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): mixed => self::race($work));
        }

        $frame = new Frame($strand->loop, $strand, null, false);
        $frame->run(static function () use ($frame, $work): void {
            $frame->race($work);
        }, new self($frame));
        $winner = $frame->winner;
        $error = $winner?->error;

        if ($error instanceof Throwable) {
            throw $error;
        }

        /** @var T $result */
        $result = $winner?->result;

        return $result;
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
