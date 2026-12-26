<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Strand;
use Throwable;

/** @template-covariant T */
final class Task
{
    public bool $done {
        get => $this->strand->done;
    }

    /** @internal */
    public function __construct(private readonly Strand $strand) {}

    public static function sleep(float|int $seconds): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(static function () use ($seconds): void {
                self::sleep($seconds);
            });

            return;
        }

        $strand->loop->sleep($seconds);
    }

    public static function pass(): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(static function (): void {
                self::pass();
            });

            return;
        }

        $strand->loop->pass();
    }

    public function cancel(): void
    {
        $this->strand->cancel();
    }

    /** @return T */
    public function await(): mixed
    {
        $strand = $this->strand;

        if (!$strand->done) {
            $current = Loop::strand();

            if (!$current instanceof Strand) {
                return Loop::outside(fn(): mixed => $this->await());
            }

            $current->loop->park($strand->awaiters ??= new Queue());
        }

        if ($strand->error instanceof Throwable) {
            throw $strand->error;
        }

        /** @var T $result */
        $result = $strand->result;

        return $result;
    }
}
