<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;
use Throwable;

/** @internal */
final readonly class Outcome
{
    /** @param list<RecordInterface> $records */
    public function __construct(public string $name, public int $type, public ?Source $source, public ?string $server = null, public float $seconds = 0.0, public array $records = [], public ?bool $exists = null, public ?Throwable $failure = null, public int $ttl = 0) {}
}
