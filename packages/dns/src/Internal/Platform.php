<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

/** @internal */
final class Platform
{
    public static ?self $override = null;

    /** @param array<string, string> $environment */
    public function __construct(
        public readonly string $family,
        public readonly string $mdns = '/var/run/mDNSResponder',
        public readonly string $resolved = '/run/systemd/resolve/io.systemd.Resolve',
        public readonly string $resolvConf = '/etc/resolv.conf',
        public readonly string $hosts = '/etc/hosts',
        public readonly int $port = 53,
        public readonly array $environment = [],
    ) {}

    public static function current(): self
    {
        if (self::$override instanceof self) {
            return self::$override;
        }

        $environment = [];

        foreach (['LOCALDOMAIN', 'RES_OPTIONS'] as $name) {
            $value = self::variable(\getenv($name));

            if ($value !== null) {
                $environment[$name] = $value;
            }
        }

        $mdns = \getenv('DNSSD_UDS_PATH');

        return new self(PHP_OS_FAMILY, \is_string($mdns) && $mdns !== '' ? $mdns : '/var/run/mDNSResponder', environment: $environment);
    }

    /** @psalm-taint-escape unserialize */
    private static function variable(string|false $value): ?string
    {
        return \is_string($value) ? $value : null;
    }
}
