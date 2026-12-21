<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

use Closure;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError;

final class Caught
{
    public static function protocolError(Closure $run): ?ProtocolError
    {
        try {
            $run();
        } catch (ProtocolError $error) {
            return $error;
        }

        return null;
    }
}
