<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Override;
use PsrComponents\Dns\ResolverInterface;

/**
 * @internal
 */
final readonly class BlockingResolver implements ResolverInterface
{
    private bool $sockets;

    public function __construct(?bool $sockets = null)
    {
        $this->sockets = $sockets ?? function_exists('socket_addrinfo_lookup');
    }

    /** @return non-empty-list<string> */
    #[Override]
    public function resolve(string $name): array
    {
        if (inet_pton($name) !== false) {
            return [$name];
        }

        [$found] = Quietly::run(fn(): array => $this->sockets ? self::bothFamilies($name) : self::ipv4($name));

        return $found !== [] ? $found : throw new BlockingLookupFailed($name, "PHP's own lookup found no address for it");
    }

    #[Override]
    public function query(string $name, int $type): never
    {
        throw new BlockingLookupFailed($name, sprintf("the client's default resolver on Windows uses PHP's own lookup, which finds addresses only and cannot ask for records of type %d", $type));
    }

    /** @return list<string> */
    private static function bothFamilies(string $name): array
    {
        $found = socket_addrinfo_lookup($name, null, ['ai_socktype' => SOCK_STREAM]);
        $addresses = [];

        foreach ($found === false ? [] : $found as $info) {
            /** @var array{ai_addr: array{sin_addr?: string, sin6_addr?: string}} $explained */
            $explained = socket_addrinfo_explain($info);
            $address = $explained['ai_addr']['sin6_addr'] ?? $explained['ai_addr']['sin_addr'] ?? null;

            if ($address !== null) {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }

    /** @return list<string> */
    private static function ipv4(string $name): array
    {
        $found = gethostbynamel($name);

        return $found === false ? [] : array_values(array_unique($found));
    }
}
