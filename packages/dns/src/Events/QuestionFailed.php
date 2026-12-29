<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Events;

use PsrComponents\Dns\Source;
use Throwable;

final readonly class QuestionFailed
{
    public function __construct(public string $name, public int $type, public Source $source, public ?string $server, public float $seconds, public Throwable $exception) {}
}
