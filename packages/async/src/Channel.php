<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use Generator;
use IteratorAggregate;
use Override;
use PsrComponents\Async\Exceptions\ChannelClosed;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Selection;
use PsrComponents\Async\Internal\Strand;
use PsrComponents\Async\Internal\Waiter;

/**
 * @template T
 * @implements IteratorAggregate<int, T>
 */
final class Channel implements IteratorAggregate
{
    /** @var array<int, T> */
    private array $buffer = [];

    private int $head = 0;

    private bool $closed = false;

    private readonly Queue $senders;

    private readonly Queue $receivers;

    public function __construct(private readonly int $capacity = 0)
    {
        if ($capacity < 0) {
            throw new InvalidOption('capacity', sprintf('must be at least 0, not %d; pass 0 for a channel whose every send waits for a receiver', $capacity));
        }

        $this->senders = new Queue();
        $this->receivers = new Queue();
    }

    /** @param T $value */
    public function send(mixed $value): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(function () use ($value): void {
                $this->send($value);
            });

            return;
        }

        $loop = $strand->loop;

        if (!$this->closed && (count($this->buffer) < $this->capacity || !$this->receivers->isEmpty())) {
            $loop->tick();
        }

        if ($this->closed) {
            throw new ChannelClosed(true);
        }

        while (($receiver = $this->receivers->shift()) instanceof Waiter) {
            if ($receiver instanceof Strand) {
                $receiver->loop->wake($receiver, $value);

                return;
            }

            if ($receiver instanceof Selection && $receiver->strand->state === Strand::WAITING) {
                $receiver->strand->loop->wake($receiver->strand, [$receiver->key, $value]);

                return;
            }
        }

        if (count($this->buffer) < $this->capacity) {
            $this->buffer[] = $value;

            return;
        }

        $strand->value = $value;

        try {
            $loop->park($this->senders);
        } finally {
            $strand->value = null;
        }
    }

    /** @return T */
    public function receive(): mixed
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): mixed => $this->receive());
        }

        if ($this->buffer !== [] || !$this->senders->isEmpty()) {
            $strand->loop->tick();

            if ($this->buffer !== [] || !$this->senders->isEmpty()) {
                return $this->take();
            }
        }

        if ($this->closed) {
            throw new ChannelClosed(false);
        }

        /** @var T */
        return $strand->loop->park($this->receivers);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        while (($sender = $this->senders->shift()) instanceof Strand) {
            $sender->loop->fail($sender, new ChannelClosed(true));
        }

        while (($receiver = $this->receivers->shift()) instanceof Waiter) {
            if ($receiver instanceof Strand) {
                $receiver->loop->fail($receiver, new ChannelClosed(false));
            } elseif ($receiver instanceof Selection) {
                $receiver->strand->loop->wake($receiver->strand);
            }
        }
    }

    /** @return Generator<int, T, mixed, void> */
    #[Override]
    public function getIterator(): Generator
    {
        for ($key = 0; ; ++$key) {
            try {
                $value = $this->receive();
            } catch (ChannelClosed) {
                return;
            }

            yield $key => $value;
        }
    }

    /**
     * @param Channel<mixed> ...$from
     * @return array{int|string, mixed}
     */
    public static function select(Channel ...$from): array
    {
        if ($from === []) {
            throw new InvalidOption('from', 'must hold at least one channel, since a select on none could never receive a value');
        }

        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): array => self::select(...$from));
        }

        $loop = $strand->loop;
        $ticked = false;

        for (;;) {
            $open = false;

            foreach ($from as $key => $channel) {
                if ($channel->buffer !== [] || !$channel->senders->isEmpty()) {
                    if ($ticked) {
                        return [$key, $channel->take()];
                    }

                    $ticked = true;
                    $loop->tick();

                    continue 2;
                }

                $open = $open || !$channel->closed;
            }

            if (!$open) {
                throw new ChannelClosed(false);
            }

            $waiting = [];

            foreach ($from as $key => $channel) {
                if (!$channel->closed) {
                    $selection = new Selection($strand, $key);
                    $channel->receivers->push($selection);
                    $waiting[] = $selection;
                }
            }

            try {
                /** @var ?array{int|string, mixed} $chosen */
                $chosen = $loop->park();
            } finally {
                foreach ($waiting as $selection) {
                    $selection->queue?->remove($selection);
                }
            }

            if ($chosen !== null) {
                return $chosen;
            }
        }
    }

    /** @return T */
    private function take(): mixed
    {
        $sender = $this->senders->shift();

        if ($this->buffer === [] && $sender instanceof Strand) {
            /** @var T $value */
            $value = $sender->value;
        } else {
            $value = $this->buffer[$this->head];
            unset($this->buffer[$this->head++]);

            if (!$sender instanceof Strand) {
                return $value;
            }

            /** @var T $moved */
            $moved = $sender->value;
            $this->buffer[] = $moved;
        }

        $sender->loop->wake($sender);

        return $value;
    }
}
