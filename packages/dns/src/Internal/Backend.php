<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

/** @internal */
interface Backend
{
    /** @return array{Outcome, Outcome} */
    public function addresses(string $name, Trace $trace): array;

    public function records(string $name, int $type, Trace $trace): Outcome;

    public function names(string $address, Trace $trace): Outcome;

    public function close(): void;
}
