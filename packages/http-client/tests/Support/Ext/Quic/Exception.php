<?php

declare(strict_types=1);

namespace PsrComponents\Http\Ext\Quic;

use RuntimeException;

final class Exception extends RuntimeException
{
    public const int RESOLVE = 1;

    public const int CONNECT = 2;

    public const int REFUSED = 3;

    public const int UNREACHABLE = 4;

    public const int VERSION_NEGOTIATION = 5;

    public const int HANDSHAKE = 6;

    public const int PROTOCOL = 7;

    public const int PEER_CLOSED = 8;

    public const int CLOSED = 9;

    public const int IDLE = 10;

    public const int STATELESS_RESET = 11;

    public function __construct(
        public readonly int $event,
        public readonly string $reason = '',
        public readonly ?int $error = null,
        public readonly bool $application = false,
        public readonly ?int $alert = null,
        public readonly ?int $nanoseconds = null,
    ) {
        parent::__construct($reason);
    }
}
