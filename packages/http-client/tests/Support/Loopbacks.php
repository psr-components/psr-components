<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use LogicException;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Async\Testing\Loopback;
use ReflectionProperty;

final class Loopbacks
{
    /** @return array{Connection, Connection} */
    public static function pair(int $buffer, bool $secure): array
    {
        [$near, $far] = Loopback::pair($buffer);

        if ($secure) {
            $socket = new ReflectionProperty(Connection::class, 'socket')->getValue($near);

            if (!$socket instanceof Socket) {
                throw new LogicException('A Loopback connection holds its socket in $socket.');
            }

            $socket->tls = new TlsInfo('TLSv1.3', 'TLS_AES_128_GCM_SHA256', 'h2');
        }

        return [$near, $far];
    }
}
