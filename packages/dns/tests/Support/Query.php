<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

final readonly class Query
{
    public function __construct(public string $transport, public int $connection, public int $number, public int $id, public string $name, public int $type, public bool $edns, public string $bytes) {}

    public function reply(): Response
    {
        return new Response($this->id, $this->name, $this->type);
    }
}
