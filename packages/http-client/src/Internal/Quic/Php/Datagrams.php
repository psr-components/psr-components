<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
interface Datagrams
{
    /** @return resource */
    public function socket();

    public function send(string $datagram): void;

    public function receive(): ?string;

    public function close(): void;
}
