<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
final class FlowCredit
{
    private int $used = 0;

    private bool $starved = false;

    private ?int $reported = null;

    public function __construct(private int $limit) {}

    public function limit(): int
    {
        return $this->limit;
    }

    public function used(): int
    {
        return $this->used;
    }

    public function available(): int
    {
        return $this->limit - $this->used;
    }

    public function want(int $amount): int
    {
        if ($amount <= $this->available()) {
            return $amount;
        }

        $this->starved = true;

        return $this->available();
    }

    public function consume(int $amount): void
    {
        $this->used += $amount;
    }

    public function raise(int $limit): void
    {
        if ($limit > $this->limit) {
            $this->limit = $limit;
            $this->starved = false;
        }
    }

    public function blocked(): ?int
    {
        if (!$this->starved || $this->reported === $this->limit) {
            return null;
        }

        return $this->reported = $this->limit;
    }

    public function advance(int $consumed, int $window): ?int
    {
        $target = $consumed + $window;

        if ($target - $this->limit < max(1, intdiv($window, 2))) {
            return null;
        }

        return $this->limit = $target;
    }
}
