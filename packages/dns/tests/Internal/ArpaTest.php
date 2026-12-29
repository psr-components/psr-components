<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Internal\Arpa;

it('names an address under in-addr.arpa or ip6.arpa, dropping a zone', function (string $address, string $name): void {
    expect(Arpa::name($address))->toBe($name);
})->with([
    'IPv4' => ['192.0.2.1', '1.2.0.192.in-addr.arpa'],
    'IPv6' => ['2001:db8::1', '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa'],
    'IPv6 in capitals' => ['2001:DB8::ABCD', 'd.c.b.a.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa'],
    'IPv6 with a zone' => ['fe80::1%en0', '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.e.f.ip6.arpa'],
    'IPv4 inside IPv6' => ['::ffff:192.0.2.1', '1.0.2.0.0.0.0.c.f.f.f.f.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.ip6.arpa'],
]);

it('refuses what is not an IP address as the address option', function (string $address): void {
    try {
        Arpa::name($address);
    } catch (InvalidOption $e) {
        expect($e->option)->toBe('address')->and($e->getMessage())->toContain($address);

        return;
    }

    throw new RuntimeException('Arpa named something that is not an address.');
})->with(['not-an-address', '192.0.2', '', 'fe80::1%']);
