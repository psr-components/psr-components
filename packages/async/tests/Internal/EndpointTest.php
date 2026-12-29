<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Endpoint;
use PsrComponents\Async\Internal\Kind;

it('takes an IP address, with a zone on IPv6, and builds its URI and label', function (string $address, string $uri): void {
    $endpoint = Endpoint::tcp($address, 80, 'address');

    expect($endpoint->kind)->toBe(Kind::Tcp)
        ->and($endpoint->address)->toBe($address)
        ->and($endpoint->port)->toBe(80)
        ->and($endpoint->uri())->toBe($uri)
        ->and($endpoint->label)->toBe(substr($uri, 6));
})->with([
    'IPv4' => ['127.0.0.1', 'tcp://127.0.0.1:80'],
    'IPv6' => ['::1', 'tcp://[::1]:80'],
    'a named zone' => ['fe80::1%en0', 'tcp://[fe80::1%en0]:80'],
    'a VLAN zone' => ['fe80::1%eth0.100', 'tcp://[fe80::1%eth0.100]:80'],
    'a numbered zone' => ['::1%3', 'tcp://[::1%3]:80'],
    'IPv4 in IPv6' => ['::ffff:192.0.2.1', 'tcp://[::ffff:192.0.2.1]:80'],
    'the highest IPv4 address' => ['255.255.255.255', 'tcp://255.255.255.255:80'],
    'a zone of 32 characters' => ['fe80::1%' . str_repeat('z', 32), 'tcp://[fe80::1%' . str_repeat('z', 32) . ']:80'],
]);

it('refuses anything but an IP address, and says to resolve a name with psr-components/dns', function (string $address): void {
    expect(static fn() => Endpoint::tcp($address, 80, 'host'))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('host')->and($error->getMessage())->toContain('psr-components/dns');
    });
})->with([
    'an empty zone' => 'fe80::1%',
    'a bracket in the zone' => 'fe80::1%en0]x',
    'a slash in the zone' => 'fe80::1%a/b',
    'a zone on IPv4' => '127.0.0.1%lo0',
    'a zone of 33 characters' => 'fe80::1%' . str_repeat('z', 33),
    'a host name' => 'localhost',
    'nothing' => '',
    'a port' => '127.0.0.1:80',
    'brackets' => '[::1]',
    'a space' => ' 127.0.0.1',
    'a leading zero' => '0127.0.0.1',
    'an octet over 255' => '127.0.0.256',
    'three octets' => '127.0.1',
    'two gaps' => '1::2::3',
    'a leading zero in IPv4 in IPv6' => '::ffff:0192.0.2.1',
    'a zone on a host name' => 'localhost%en0',
]);

it('takes ports 1 to 65,535, and 0 too where the system may choose', function (): void {
    expect(Endpoint::tcp('127.0.0.1', 1, 'address')->port)->toBe(1)
        ->and(Endpoint::tcp('127.0.0.1', 65_535, 'address')->port)->toBe(65_535)
        ->and(Endpoint::tcp('127.0.0.1', 0, 'host', any: true)->port)->toBe(0);

    foreach ([[0, false], [-1, false], [65_536, false], [-1, true], [65_536, true]] as [$port, $any]) {
        expect(static fn() => Endpoint::tcp('127.0.0.1', $port, 'address', $any))->toThrow(static function (InvalidOption $error): void {
            expect($error->option)->toBe('port');
        });
    }
});

it('takes a Unix path shorter than 104 bytes and uses it as its label', function (): void {
    $path = '/tmp/' . str_repeat('p', 98);
    $endpoint = Endpoint::unix($path);

    expect($endpoint->kind)->toBe(Kind::Unix)
        ->and($endpoint->address)->toBe($path)
        ->and($endpoint->port)->toBeNull()
        ->and($endpoint->uri())->toBe('unix://' . $path)
        ->and($endpoint->label)->toBe($path)
        ->and(Endpoint::unix('relative.sock')->uri())->toBe('unix://relative.sock');
});

it('refuses an empty Unix path, one with a NUL byte and one of 104 bytes', function (string $path): void {
    expect(static fn() => Endpoint::unix($path))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('path');
    });
})->with(['empty' => '', 'a NUL byte' => "/tmp/a\0b", '104 bytes' => '/tmp/' . str_repeat('p', 99)]);

it('takes a UDP address as it takes a TCP one, zone included', function (string $address, string $uri): void {
    $endpoint = Endpoint::udp($address, 53, 'address');

    expect($endpoint->kind)->toBe(Kind::Udp)
        ->and($endpoint->address)->toBe($address)
        ->and($endpoint->port)->toBe(53)
        ->and($endpoint->uri())->toBe($uri)
        ->and(Endpoint::udp($address, 0, 'host', any: true)->port)->toBe(0)
        ->and(static fn() => Endpoint::udp($address, 0, 'address'))->toThrow(InvalidOption::class)
        ->and(static fn() => Endpoint::udp('localhost', 53, 'host'))->toThrow(static function (InvalidOption $error): void {
            expect($error->option)->toBe('host');
        });
})->with([
    'IPv4' => ['127.0.0.1', 'udp://127.0.0.1:53'],
    'IPv6' => ['::1', 'udp://[::1]:53'],
    'a zone' => ['fe80::1%en0', 'udp://[fe80::1%en0]:53'],
]);

it('reads a peer as receiveFrom() reports it, with a zone where the caller adds one', function (string $to, string $address, int $port): void {
    $endpoint = Endpoint::peer($to);

    expect($endpoint->kind)->toBe(Kind::Udp)
        ->and($endpoint->address)->toBe($address)
        ->and($endpoint->port)->toBe($port)
        ->and($endpoint->label)->toBe($to);
})->with([
    'IPv4' => ['127.0.0.1:53', '127.0.0.1', 53],
    'IPv6' => ['[::1]:53', '::1', 53],
    'a zone' => ['[fe80::1%en0]:5353', 'fe80::1%en0', 5_353],
    'the highest port' => ['192.0.2.1:65535', '192.0.2.1', 65_535],
]);

it('says in its refusal that receiveFrom() reports no zone, so that the caller adds the one a link-local peer needs', function (): void {
    expect(static fn() => Endpoint::peer('127.0.0.1'))->toThrow(InvalidOption::class, "The to option takes an address and a port as receiveFrom() reports them (127.0.0.1:53 or [::1]:53), and for a link-local address with the zone added, which receiveFrom() never reports ([fe80::1%en0]:53), not '127.0.0.1'.");
});

it('refuses a peer that is not an IP address and a port as receiveFrom() reports them', function (string $to): void {
    expect(static fn() => Endpoint::peer($to))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('to');
    });
})->with([
    'nothing' => '',
    'no port' => '127.0.0.1',
    'IPv6 without brackets' => '::1:53',
    'IPv4 in brackets' => '[127.0.0.1]:53',
    'a host name' => 'localhost:53',
    'port 0' => '127.0.0.1:0',
    'a port over 65,535' => '127.0.0.1:65536',
    'a port of six digits' => '127.0.0.1:100000',
    'empty brackets' => '[]:53',
    'a bad zone' => '[fe80::1%]:53',
    'a trailing space' => '127.0.0.1:53 ',
]);
