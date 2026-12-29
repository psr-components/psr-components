<?php

declare(strict_types=1);

use PsrComponents\Dns\Internal\Platform;
use PsrComponents\Dns\Tests\Support\Machine;

it('is the override when a test set one', function (): void {
    $machine = Machine::make('Darwin');
    Platform::$override = $machine;

    expect(Platform::current())->toBe($machine);
});

it('is this machine otherwise', function (): void {
    $before = [getenv('DNSSD_UDS_PATH'), getenv('LOCALDOMAIN'), getenv('RES_OPTIONS')];
    putenv('DNSSD_UDS_PATH=/tmp/custom-mdns');
    putenv('LOCALDOMAIN=a.example');
    putenv('RES_OPTIONS=ndots:3');

    try {
        $platform = Platform::current();
    } finally {
        foreach (['DNSSD_UDS_PATH', 'LOCALDOMAIN', 'RES_OPTIONS'] as $index => $name) {
            putenv($before[$index] === false ? $name : $name . '=' . $before[$index]);
        }
    }

    expect($platform->family)->toBe(PHP_OS_FAMILY)
        ->and($platform->mdns)->toBe('/tmp/custom-mdns')
        ->and($platform->resolved)->toBe('/run/systemd/resolve/io.systemd.Resolve')
        ->and($platform->resolvConf)->toBe('/etc/resolv.conf')
        ->and($platform->hosts)->toBe('/etc/hosts')
        ->and($platform->port)->toBe(53)
        ->and($platform->environment)->toBe(['LOCALDOMAIN' => 'a.example', 'RES_OPTIONS' => 'ndots:3']);
});

it('uses the default mDNSResponder path and an empty environment when none is set', function (): void {
    $before = [getenv('DNSSD_UDS_PATH'), getenv('LOCALDOMAIN'), getenv('RES_OPTIONS')];
    putenv('DNSSD_UDS_PATH');
    putenv('LOCALDOMAIN');
    putenv('RES_OPTIONS');

    try {
        $platform = Platform::current();
    } finally {
        foreach (['DNSSD_UDS_PATH', 'LOCALDOMAIN', 'RES_OPTIONS'] as $index => $name) {
            if ($before[$index] !== false) {
                putenv($name . '=' . $before[$index]);
            }
        }
    }

    expect($platform->mdns)->toBe('/var/run/mDNSResponder')
        ->and($platform->environment)->toBe([]);
});

it('writes the files the test gives and names files that do not exist for the rest', function (): void {
    $machine = Machine::make('Linux', "nameserver 192.0.2.1\n", null, 5353, ['LOCALDOMAIN' => 'x']);

    expect(file_get_contents($machine->resolvConf))->toBe("nameserver 192.0.2.1\n")
        ->and(file_exists($machine->hosts))->toBeFalse()
        ->and(file_exists($machine->mdns))->toBeFalse()
        ->and(file_exists($machine->resolved))->toBeFalse()
        ->and($machine->port)->toBe(5353)
        ->and($machine->environment)->toBe(['LOCALDOMAIN' => 'x'])
        ->and($machine->resolvConf)->toBe(Machine::path('resolv.conf'));

    $other = Machine::make('Darwin', null, "127.0.0.1 localhost\n", mdns: '/x/mdns', resolved: '/x/resolved');

    expect(file_get_contents($other->hosts))->toBe("127.0.0.1 localhost\n")
        ->and($other->mdns)->toBe('/x/mdns')
        ->and($other->resolved)->toBe('/x/resolved');
});

it('removes the directories on clean', function (): void {
    $machine = Machine::make('Linux', "x\n");
    $directory = dirname($machine->resolvConf);
    Machine::clean();

    expect(is_dir($directory))->toBeFalse();
});
