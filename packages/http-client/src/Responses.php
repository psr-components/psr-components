<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Exceptions\BatchFailed;

final readonly class Responses
{
    /**
     * @param array<array-key, ResponseInterface> $responses
     * @param array<array-key, ClientExceptionInterface> $failures
     */
    public function __construct(public array $responses = [], public array $failures = []) {}

    public function throwIfAnyFailed(): void
    {
        if ($this->failures !== []) {
            throw new BatchFailed($this->failures, count($this->responses) + count($this->failures));
        }
    }
}
