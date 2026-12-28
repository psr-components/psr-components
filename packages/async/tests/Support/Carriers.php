<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Net\Certificate;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsServer;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Testing\Loopback;
use RuntimeException;

final class Carriers
{
    private static ?Certificates $certificate = null;

    /** @return array<string, array{Closure(Closure): mixed, Closure(): array{Connection, Connection}}> */
    public static function all(): array
    {
        return self::only(...array_keys(self::carriers()));
    }

    /** @return array<string, array{Closure(Closure): mixed, Closure(): array{Connection, Connection}}> */
    public static function only(string ...$carriers): array
    {
        $pairs = self::carriers();
        $cases = [];

        foreach ($carriers as $carrier) {
            foreach (Backends::runners() as $backend => [$run]) {
                $cases[$carrier . ' on ' . $backend] = [$run, $pairs[$carrier]];
            }
        }

        return $cases;
    }

    public static function path(): string
    {
        $path = sys_get_temp_dir() . '/a' . bin2hex(random_bytes(4));

        return strlen($path) <= 60 ? $path : throw new RuntimeException("The temporary directory's path is too long for a Unix socket path of at most 60 bytes: {$path}");
    }

    /** @return array<string, Closure(): array{Connection, Connection}> */
    private static function carriers(): array
    {
        return [
            'pair' => Sockets::pair(...),
            'loopback' => static fn(): array => Loopback::pair(),
            'tcp' => self::tcp(...),
            'unix' => self::unix(...),
            ...extension_loaded('openssl') ? ['tls' => self::tls(...)] : [],
        ];
    }

    /** @return array{Connection, Connection} */
    private static function tcp(): array
    {
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 5);
        $server = $listener->accept(timeout: 5) ?? throw new RuntimeException('The TCP listener accepted nothing within 5 seconds.');
        $listener->close();

        return [$client, $server];
    }

    /** @return array{Connection, Connection} */
    private static function tls(): array
    {
        [$client, $server] = self::tcp();
        $certificate = self::$certificate ??= Certificates::issue(['localhost']);
        Scope::open(static function (Scope $scope) use ($client, $server, $certificate): void {
            $scope->spawn(static fn() => $server->secure(new TlsServer(new Certificate($certificate->chain, $certificate->key)), timeout: 5));
            $client->secure(new TlsClient('localhost', caFile: $certificate->chain), timeout: 5);
        });
        $server->write('.', timeout: 5);

        return $client->read(1, timeout: 5) === '.' ? [$client, $server] : throw new RuntimeException('The TLS pair did not carry its first byte within 5 seconds.');
    }

    /** @return array{Connection, Connection} */
    private static function unix(): array
    {
        $listener = Unix::listen(self::path());
        $client = Unix::connect($listener->local, timeout: 5);
        $server = $listener->accept(timeout: 5) ?? throw new RuntimeException('The Unix listener accepted nothing within 5 seconds.');
        $listener->close();

        return [$client, $server];
    }
}
