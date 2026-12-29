<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Caa;
use PsrComponents\Dns\Record\Cname;
use PsrComponents\Dns\Record\Dname;
use PsrComponents\Dns\Record\Mx;
use PsrComponents\Dns\Record\Naptr;
use PsrComponents\Dns\Record\Ns;
use PsrComponents\Dns\Record\Ptr;
use PsrComponents\Dns\Record\Raw;
use PsrComponents\Dns\Record\Soa;
use PsrComponents\Dns\Record\Srv;
use PsrComponents\Dns\Record\Sshfp;
use PsrComponents\Dns\Record\Svcb;
use PsrComponents\Dns\Record\Tlsa;
use PsrComponents\Dns\Record\Txt;
use PsrComponents\Dns\RecordInterface;

/** @internal */
final class Records
{
    public static function from(string $name, int $type, int $ttl, string $rdata): RecordInterface
    {
        $record = self::at($name, $type, $ttl, $rdata, 0, \strlen($rdata));

        if ($record->data !== $rdata) {
            throw new Malformed('a name is compressed in data that stands alone');
        }

        return $record;
    }

    public static function at(string $name, int $type, int $ttl, string $message, int $offset, int $length): RecordInterface
    {
        return match ($type) {
            1 => $length === 4
                ? new A($name, 1, $ttl, $data = substr($message, $offset, 4), (string) inet_ntop($data))
                : throw new Malformed('an A record is not 4 bytes long'),
            2 => new Ns($name, 2, $ttl, ...self::alone($message, $offset, $length, 'an NS')),
            5 => new Cname($name, 5, $ttl, ...self::alone($message, $offset, $length, 'a CNAME')),
            6 => self::soa($name, $ttl, $message, $offset, $length),
            12 => new Ptr($name, 12, $ttl, ...self::alone($message, $offset, $length, 'a PTR')),
            15 => self::mx($name, $ttl, $message, $offset, $length),
            16 => self::txt($name, $ttl, $message, $offset, $length),
            28 => $length === 16
                ? new Aaaa($name, 28, $ttl, $data = substr($message, $offset, 16), (string) inet_ntop($data))
                : throw new Malformed('an AAAA record is not 16 bytes long'),
            33 => self::srv($name, $ttl, $message, $offset, $length),
            35 => self::naptr($name, $ttl, $message, $offset, $length),
            39 => new Dname($name, 39, $ttl, ...self::alone($message, $offset, $length, 'a DNAME')),
            44 => $length >= 2
                ? new Sshfp($name, 44, $ttl, substr($message, $offset, $length), \ord($message[$offset]), \ord($message[$offset + 1]), substr($message, $offset + 2, $length - 2))
                : throw new Malformed('an SSHFP record is shorter than its two numbers'),
            52 => $length >= 3
                ? new Tlsa($name, 52, $ttl, substr($message, $offset, $length), \ord($message[$offset]), \ord($message[$offset + 1]), \ord($message[$offset + 2]), substr($message, $offset + 3, $length - 3))
                : throw new Malformed('a TLSA record is shorter than its three numbers'),
            64 => self::svcb($name, 64, $ttl, $message, $offset, $length, 'an SVCB record'),
            65 => self::svcb($name, 65, $ttl, $message, $offset, $length, 'an HTTPS record'),
            257 => self::caa($name, $ttl, $message, $offset, $length),
            default => new Raw($name, $type, $ttl, substr($message, $offset, $length)),
        };
    }

    /** @return array{string, string} */
    private static function alone(string $message, int $offset, int $length, string $type): array
    {
        [$name, $after] = Names::read($message, $offset);

        if ($after !== $offset + $length) {
            throw new Malformed(\sprintf('the data of %s record is not one name', $type));
        }

        return [Names::wire($name), $name];
    }

    private static function soa(string $name, int $ttl, string $message, int $offset, int $length): Soa
    {
        [$primary, $after] = Names::read($message, $offset);
        [$mailbox, $after] = Names::read($message, $after);

        if ($after + 20 !== $offset + $length) {
            throw new Malformed('the data of an SOA record is not two names and five numbers');
        }

        return new Soa(
            $name,
            6,
            $ttl,
            Names::wire($primary) . Names::wire($mailbox) . substr($message, $after, 20),
            $primary,
            $mailbox,
            self::long($message, $after),
            self::long($message, $after + 4),
            self::long($message, $after + 8),
            self::long($message, $after + 12),
            self::long($message, $after + 16),
        );
    }

    private static function mx(string $name, int $ttl, string $message, int $offset, int $length): Mx
    {
        [$exchange, $after] = Names::read($message, $offset + 2);

        if ($after !== $offset + $length) {
            throw new Malformed('the data of an MX record is not a preference and one name');
        }

        return new Mx($name, 15, $ttl, substr($message, $offset, 2) . Names::wire($exchange), self::short($message, $offset), $exchange);
    }

    private static function txt(string $name, int $ttl, string $message, int $offset, int $length): Txt
    {
        $end = $offset + $length;
        $strings = [];

        for ($at = $offset; $at < $end; $at += 1 + $size) {
            $size = \ord($message[$at]);

            if ($at + 1 + $size > $end) {
                throw new Malformed('a string of a TXT record runs past its data');
            }

            $strings[] = substr($message, $at + 1, $size);
        }

        if ($strings === []) {
            throw new Malformed('a TXT record has no strings');
        }

        return new Txt($name, 16, $ttl, substr($message, $offset, $length), $strings, implode('', $strings));
    }

    private static function srv(string $name, int $ttl, string $message, int $offset, int $length): Srv
    {
        [$target, $after] = Names::read($message, $offset + 6);

        if ($after !== $offset + $length) {
            throw new Malformed('the data of an SRV record is not three numbers and one name');
        }

        return new Srv($name, 33, $ttl, substr($message, $offset, 6) . Names::wire($target), self::short($message, $offset), self::short($message, $offset + 2), self::short($message, $offset + 4), $target);
    }

    private static function naptr(string $name, int $ttl, string $message, int $offset, int $length): Naptr
    {
        $end = $offset + $length;
        $at = $offset + 4;
        $flags = self::string($message, $at, $end);
        $at += 1 + \strlen($flags);
        $services = self::string($message, $at, $end);
        $at += 1 + \strlen($services);
        $regexp = self::string($message, $at, $end);
        $at += 1 + \strlen($regexp);
        [$replacement, $after] = Names::read($message, $at);

        if ($after !== $end) {
            throw new Malformed('the data of a NAPTR record is not two numbers, three strings and one name');
        }

        return new Naptr($name, 35, $ttl, substr($message, $offset, $at - $offset) . Names::wire($replacement), self::short($message, $offset), self::short($message, $offset + 2), $flags, $services, $regexp, $replacement);
    }

    private static function caa(string $name, int $ttl, string $message, int $offset, int $length): Caa
    {
        $tag = $length < 2 ? 0 : \ord($message[$offset + 1]);

        if ($tag === 0 || 2 + $tag > $length) {
            throw new Malformed('the data of a CAA record is not flags, a tag and a value');
        }

        return new Caa($name, 257, $ttl, substr($message, $offset, $length), (\ord($message[$offset]) & 0x80) !== 0, substr($message, $offset + 2, $tag), substr($message, $offset + 2 + $tag, $length - 2 - $tag));
    }

    private static function svcb(string $name, int $type, int $ttl, string $message, int $offset, int $length, string $record): Svcb
    {
        $end = $offset + $length;
        [$target, $from] = Names::read($message, $offset + 2);
        $params = [];
        $last = -1;

        if ($from > $end) {
            throw new Malformed(\sprintf('the target of %s runs past its data', $record));
        }

        for ($at = $from; $at < $end; $at += 4 + $size) {
            $size = $at + 4 > $end ? 0 : self::short($message, $at + 2);

            if ($at + 4 + $size > $end) {
                throw new Malformed(\sprintf('a parameter of %s runs past its data', $record));
            }

            $key = self::short($message, $at);

            if ($key <= $last) {
                throw new Malformed(\sprintf('the keys of %s do not strictly increase', $record));
            }

            $params[$key] = substr($message, $at + 4, $size);
            $last = $key;
        }

        $priority = self::short($message, $offset);

        if (isset($params[0]) && ($params[0] === '' || \strlen($params[0]) % 2 !== 0)) {
            throw new Malformed(\sprintf('the mandatory keys of %s are not whole keys', $record));
        }

        if ($priority !== 0 && isset($params[0]) && !self::listed($params[0], $params)) {
            throw new Malformed(\sprintf('the mandatory keys of %s are not keys it has, each once and in increasing order', $record));
        }

        if (isset($params[2]) && $params[2] !== '') {
            throw new Malformed(\sprintf('the no-default-alpn of %s has a value', $record));
        }

        if ($priority !== 0 && isset($params[2]) && !isset($params[1])) {
            throw new Malformed(\sprintf('the no-default-alpn of %s has no alpn beside it', $record));
        }

        if (isset($params[3]) && \strlen($params[3]) !== 2) {
            throw new Malformed(\sprintf('the port of %s is not 2 bytes long', $record));
        }

        return new Svcb(
            $name,
            $type,
            $ttl,
            substr($message, $offset, 2) . Names::wire($target) . substr($message, $from, $end - $from),
            $priority,
            $target,
            isset($params[1]) ? self::alpn($params[1], $record) : [],
            !isset($params[2]),
            isset($params[3]) ? self::short($params[3], 0) : null,
            self::hints($params[4] ?? null, 4, 'IPv4', $record),
            self::hints($params[6] ?? null, 16, 'IPv6', $record),
            $params[5] ?? null,
            $params,
        );
    }

    /** @return list<string> */
    private static function alpn(string $value, string $record): array
    {
        $end = \strlen($value);
        $protocols = [];

        for ($at = 0; $at < $end; $at += 1 + $size) {
            $size = \ord($value[$at]);

            if ($size === 0 || $at + 1 + $size > $end) {
                throw new Malformed(\sprintf('a protocol in the alpn of %s is empty or runs past it', $record));
            }

            $protocols[] = substr($value, $at + 1, $size);
        }

        if ($protocols === []) {
            throw new Malformed(\sprintf('the alpn of %s names no protocol', $record));
        }

        return $protocols;
    }

    /** @param array<int, string> $params */
    private static function listed(string $mandatory, array $params): bool
    {
        $listed = true;
        $last = 0;

        for ($at = 0; $listed && $at < \strlen($mandatory); $at += 2) {
            $key = self::short($mandatory, $at);
            $listed = $key > $last && isset($params[$key]);
            $last = $key;
        }

        return $listed;
    }

    /**
     * @param 4|16 $size
     *
     * @return list<string>
     */
    private static function hints(?string $value, int $size, string $family, string $record): array
    {
        if ($value === null) {
            return [];
        }

        if ($value === '' || \strlen($value) % $size !== 0) {
            throw new Malformed(\sprintf('the %s hints of %s are not whole addresses', $family, $record));
        }

        return array_map(static fn(string $address): string => (string) inet_ntop($address), str_split($value, $size));
    }

    private static function string(string $message, int $at, int $end): string
    {
        $size = $at < $end ? \ord($message[$at]) : 0;

        if ($at + 1 + $size > $end) {
            throw new Malformed('a string of a NAPTR record runs past its data');
        }

        return substr($message, $at + 1, $size);
    }

    private static function short(string $bytes, int $offset): int
    {
        return (\ord($bytes[$offset]) << 8) | \ord($bytes[$offset + 1]);
    }

    private static function long(string $bytes, int $offset): int
    {
        return (self::short($bytes, $offset) << 16) | self::short($bytes, $offset + 2);
    }
}
