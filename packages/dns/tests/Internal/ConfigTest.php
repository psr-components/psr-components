<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Internal\Config;

it('accepts each form of a server', function (string $server, array $expected): void {
    expect(Config::of([$server], [], 1, 5, 2, false)->servers)->toBe([$expected]);
})->with([
    'v4' => ['192.0.2.53', ['192.0.2.53', 53]],
    'v4 with a port' => ['192.0.2.53:5353', ['192.0.2.53', 5353]],
    'v6' => ['2001:db8::53', ['2001:db8::53', 53]],
    'v6 in brackets' => ['[2001:db8::53]', ['2001:db8::53', 53]],
    'v6 in brackets with a port' => ['[2001:db8::53]:5353', ['2001:db8::53', 5353]],
    'v6 with a zone' => ['fe80::1%eth0', ['fe80::1%eth0', 53]],
    'v6 with a zone in brackets and a port' => ['[fe80::1%eth0]:54', ['fe80::1%eth0', 54]],
    'the highest port' => ['192.0.2.53:65535', ['192.0.2.53', 65535]],
    'v4 with octets of 0' => ['10.0.0.1', ['10.0.0.1', 53]],
    'v6 with leading zeros in its groups' => ['2001:0db8::0053', ['2001:0db8::0053', 53]],
    'v6 that ends in a v4 address' => ['::ffff:192.0.2.53', ['::ffff:192.0.2.53', 53]],
    'v6 with a zone of the 32 bytes async takes at most' => ['fe80::1%' . str_repeat('z', 32), ['fe80::1%' . str_repeat('z', 32), 53]],
    'v6 with a zone of every kind of character async takes' => ['fe80::1%Eth0._-9', ['fe80::1%Eth0._-9', 53]],
]);

it('refuses a server it cannot use', function (string $server, string $reason): void {
    try {
        Config::of([$server], [], 1, 5, 2, false);
        $this->fail('no exception');
    } catch (InvalidOption $e) {
        expect($e->option)->toBe('servers')->and($e->reason)->toContain($reason);
    }
})->with([
    'a name' => ['dns.example', 'not an IP address'],
    'a name with a port' => ['dns.example:53', 'not an IP address'],
    'an empty string' => ['', 'not an IP address'],
    'a NUL byte and a name after an address' => ["192.0.2.53\0.evil.example", 'not an IP address'],
    'port 0' => ['192.0.2.53:0', 'port'],
    'a port too high' => ['192.0.2.53:65536', 'port'],
    'a port that is not a number' => ['192.0.2.53:http', 'port'],
    'an empty port' => ['192.0.2.53:', 'port'],
    'a bracket left open' => ['[2001:db8::53', 'unclosed'],
    'text after a bracket' => ['[2001:db8::53]x', 'port'],
    'a zone on v4' => ['192.0.2.53%eth0', 'not an IP address'],
    'an empty zone' => ['fe80::1%', 'not an IP address'],
    'a scheme' => ['udp://192.0.2.53', 'later release'],
    'a zone of 33 bytes' => ['fe80::1%' . str_repeat('z', 33), 'zone'],
    'a zone with a space' => ['fe80::1%eth 0', 'zone'],
    'a zone with a colon' => ['fe80::1%eth0:1', 'zone'],
    'a zone with a second percent sign' => ['fe80::1%eth0%1', 'zone'],
    'a zone that ends in a line feed' => ["fe80::1%eth0\n", 'zone'],
    'a zone async refuses, in brackets with a port' => ['[fe80::1%eth0/1]:53', 'zone'],
    'a leading zero in the first octet' => ['01.2.3.4', 'leading zero'],
    'a leading zero in the last octet' => ['192.0.2.053', 'leading zero'],
    'an octet of two zeros' => ['192.00.2.53', 'leading zero'],
    'a leading zero and a port' => ['192.0.02.53:5353', 'leading zero'],
    'a leading zero in the v4 end of a v6 address' => ['::ffff:192.0.2.053', 'leading zero'],
    'a leading zero in the v4 end of a v6 address in brackets' => ['[::ffff:192.0.02.53]:53', 'leading zero'],
    'a leading zero in the v4 end of a v6 address with a zone' => ['::ffff:192.0.2.053%eth0', 'leading zero'],
]);

it('refuses what Config does not hold', function (array $arguments, string $option): void {
    try {
        Config::of(...$arguments);
        $this->fail('no exception');
    } catch (InvalidOption $e) {
        expect($e->option)->toBe($option);
    }
})->with([
    'no servers' => [[[], [], 1, 5, 2, false], 'servers'],
    'a server that is not a string' => [[[53], [], 1, 5, 2, false], 'servers'],
    'a search entry that is no name' => [[['192.0.2.1'], ['bad name'], 1, 5, 2, false], 'search'],
    'a search entry that is not a string' => [[['192.0.2.1'], [1], 1, 5, 2, false], 'search'],
    'ndots below 0' => [[['192.0.2.1'], [], -1, 5, 2, false], 'ndots'],
    'ndots above 15' => [[['192.0.2.1'], [], 16, 5, 2, false], 'ndots'],
    'attempts of 0' => [[['192.0.2.1'], [], 1, 5, 0, false], 'attempts'],
]);

it('refuses a serverTimeout that is not a finite number of seconds above 0 and at most 86,400, and says so', function (float|int $serverTimeout): void {
    try {
        Config::of(['192.0.2.1'], [], 1, $serverTimeout, 2, false);
        $this->fail('no exception');
    } catch (InvalidOption $e) {
        expect($e->option)->toBe('serverTimeout')->and($e->reason)->toContain('finite')->toContain('above 0')->toContain('at most 86400');
    }
})->with([
    'not a number' => [NAN],
    'without end' => [INF],
    'without end, below 0' => [-INF],
    'exactly 0' => [0],
    '0 as a float' => [0.0],
    'a negative' => [-1.5],
    '86,401' => [86_401],
    'just over a day' => [86_400.001],
]);

it('takes a serverTimeout from just above 0 to a day of 86,400 seconds', function (float|int $serverTimeout): void {
    expect(Config::of(['192.0.2.1'], [], 1, $serverTimeout, 2, false)->timeout)->toBe((float) $serverTimeout);
})->with([
    'a millisecond' => [0.001],
    'a day' => [86_400],
    'a day as a float' => [86_400.0],
]);

it('holds what it is given', function (): void {
    expect(Config::of(['192.0.2.1', '[2001:db8::1]:54'], ['corp.example.', 'Example.NET'], 15, 3, 4, true))
        ->toEqual(new Config([['192.0.2.1', 53], ['2001:db8::1', 54]], ['corp.example', 'Example.NET'], 15, 3.0, 4, true));
});

it('reads an address strictly and gives its canonical text', function (string $address, ?string $canonical): void {
    expect([Config::ip($address), Config::packed($address) !== null, Config::canonical($address)])->toBe([$canonical !== null, $canonical !== null, $canonical]);
})->with([
    'v4' => ['192.0.2.1', '192.0.2.1'],
    'v4 with octets of 0' => ['10.0.0.1', '10.0.0.1'],
    'v6 in capitals' => ['2001:DB8::7', '2001:db8::7'],
    'v6 with leading zeros in its groups' => ['2001:0db8::0007', '2001:db8::7'],
    'v4 inside v6 in capitals' => ['::FFFF:192.0.2.1', '::ffff:192.0.2.1'],
    'v6 with a zone' => ['fe80::1%en0', 'fe80::1%en0'],
    'v6 in capitals with a zone' => ['FE80::1%En0', 'fe80::1%En0'],
    'v6 with a zone of 32 characters of every kind' => ['fe80::1%' . str_repeat('Az09._-', 4) . 'Zz9.', 'fe80::1%' . str_repeat('Az09._-', 4) . 'Zz9.'],
    'a NUL byte and a name after a v4 address' => ["127.0.0.1\0.evil.example", null],
    'a NUL byte after a v6 address' => ["2001:db8::7\0", null],
    'a line feed after an address' => ["192.0.2.1\n", null],
    'a space before an address' => [' 192.0.2.1', null],
    'a leading zero in the first octet' => ['01.2.3.4', null],
    'an octet of two zeros' => ['192.00.2.1', null],
    'a leading zero in the v4 end of a v6 address' => ['::ffff:192.0.2.01', null],
    'a leading zero in the v4 end of a v6 address with a zone' => ['::ffff:192.0.02.1%en0', null],
    'a zone with a slash' => ['fe80::1%en0/1', null],
    'a zone of 33 characters' => ['fe80::1%' . str_repeat('z', 33), null],
    'a zone with a NUL byte' => ["fe80::1%en0\0", null],
    'a zone with a second percent sign' => ['fe80::1%en0%1', null],
    'an empty zone' => ['fe80::1%', null],
    'a zone on v4' => ['192.0.2.1%en0', null],
    'a name' => ['example.com', null],
    'an empty string' => ['', null],
]);
