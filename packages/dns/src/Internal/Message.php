<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\RecordInterface;

/** @internal */
final readonly class Message
{
    /**
     * @param list<RecordInterface> $answers
     * @param list<RecordInterface> $authority
     * @param list<RecordInterface> $additional
     */
    public function __construct(public int $id, public int $flags, public int $rcode, public ?string $name, public int $type, public array $answers = [], public array $authority = [], public array $additional = [], public ?int $udpSize = null) {}
}
