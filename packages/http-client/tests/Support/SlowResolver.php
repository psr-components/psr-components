<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Override;
use PsrComponents\Async\Task;
use PsrComponents\Dns\ResolverInterface;

final class SlowResolver implements ResolverInterface
{
    public int $calls = 0;

    /** @param list<string> $addresses */
    public function __construct(private readonly float $seconds, private readonly array $addresses = ['127.0.0.1']) {}

    /** @return non-empty-list<string> */
    #[Override]
    public function resolve(string $name): array
    {
        ++$this->calls;
        Task::sleep($this->seconds);

        /** @var non-empty-list<string> */
        return $this->addresses;
    }

    #[Override]
    public function query(string $name, int $type): array
    {
        ++$this->calls;
        Task::sleep($this->seconds);

        return [];
    }
}
