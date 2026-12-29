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
    'port 0' => ['192.0.2.53:0', 'port'],
    'a port too high' => ['192.0.2.53:65536', 'port'],
    'a port that is not a number' => ['192.0.2.53:http', 'port'],
    'an empty port' => ['192.0.2.53:', 'port'],
    'a bracket left open' => ['[2001:db8::53', 'unclosed'],
    'text after a bracket' => ['[2001:db8::53]x', 'port'],
    'a zone on v4' => ['192.0.2.53%eth0', 'not an IP address'],
    'an empty zone' => ['fe80::1%', 'not an IP address'],
    'a scheme' => ['udp://192.0.2.53', 'later release'],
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
    'a serverTimeout of 0' => [[['192.0.2.1'], [], 1, 0, 2, false], 'serverTimeout'],
    'a negative serverTimeout' => [[['192.0.2.1'], [], 1, -1.5, 2, false], 'serverTimeout'],
    'attempts of 0' => [[['192.0.2.1'], [], 1, 5, 0, false], 'attempts'],
]);

it('holds what it is given', function (): void {
    expect(Config::of(['192.0.2.1', '[2001:db8::1]:54'], ['corp.example.', 'Example.NET'], 15, 3, 4, true))
        ->toEqual(new Config([['192.0.2.1', 53], ['2001:db8::1', 54]], ['corp.example', 'Example.NET'], 15, 3.0, 4, true));
});
