<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Events;

use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;

final readonly class QuestionAnswered
{
    /** @param list<RecordInterface> $records */
    public function __construct(public string $name, public int $type, public Source $source, public ?string $server, public float $seconds, public array $records, public ?bool $exists) {}
}
