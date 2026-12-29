<?php

declare(strict_types=1);

use PsrComponents\Dns\Source;
use PsrComponents\Dns\Type;

it('has the registered types in use, in order', function (): void {
    expect(array_column(Type::cases(), 'value', 'name'))->toBe([
        'A' => 1, 'Ns' => 2, 'Cname' => 5, 'Soa' => 6, 'Ptr' => 12, 'Mx' => 15, 'Txt' => 16, 'Aaaa' => 28,
        'Srv' => 33, 'Naptr' => 35, 'Dname' => 39, 'Ds' => 43, 'Sshfp' => 44, 'Rrsig' => 46, 'Nsec' => 47,
        'Dnskey' => 48, 'Tlsa' => 52, 'Svcb' => 64, 'Https' => 65, 'Any' => 255, 'Caa' => 257,
    ]);
});

it('has four sources', function (): void {
    expect(array_column(Source::cases(), 'value', 'name'))->toBe([
        'Cache' => 'cache', 'Hosts' => 'hosts', 'System' => 'system', 'Server' => 'server',
    ]);
});
