<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class ConnectFailed extends RuntimeException
{
    /**
     * @internal
     * @param array<string, string> $answers
     */
    public function __construct(public readonly ?int $port, public readonly array $answers)
    {
        $tried = [];

        foreach ($answers as $address => $answer) {
            $tried[] = "{$address}: {$answer}";
        }

        parent::__construct($port === null
            ? sprintf('Cannot connect to the Unix socket (%s). Check that a server listens on that path and that this process may open it.', implode('; ', $tried))
            : sprintf('Cannot connect on port %d (%s). Check that a server listens there and that the address is reachable, or try another address.', $port, implode('; ', $tried)));
    }
}
