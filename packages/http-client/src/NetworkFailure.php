<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

enum NetworkFailure
{
    case Resolve;
    case Connect;
    case Tls;
    case Timeout;
    case Closed;

    public function sent(): bool
    {
        return match ($this) {
            self::Resolve, self::Connect, self::Tls => false,
            self::Timeout, self::Closed => true,
        };
    }
}
