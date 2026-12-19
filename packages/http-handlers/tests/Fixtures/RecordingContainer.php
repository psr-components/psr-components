<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

use Override;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

final class RecordingContainer implements ContainerInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, Throwable> */
    public array $failures = [];

    /**
     * @param array<string, mixed> $entries
     */
    public function __construct(private array $entries = []) {}

    #[Override]
    public function get(string $id): mixed
    {
        $this->calls[] = $id;

        if (isset($this->failures[$id])) {
            throw $this->failures[$id];
        }

        return $this->entries[$id] ?? throw new RuntimeException('Unknown ' . $id);
    }

    #[Override]
    public function has(string $id): bool
    {
        $this->calls[] = 'has:' . $id;

        return \array_key_exists($id, $this->entries);
    }
}
