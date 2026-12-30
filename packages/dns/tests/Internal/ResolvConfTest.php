<?php

declare(strict_types=1);

use PsrComponents\Dns\Internal\Config;
use PsrComponents\Dns\Internal\ResolvConf;

it('reads resolv.conf as glibc does', function (): void {
    $text = "# a comment\n; another\ndomain old.example\nsearch corp.example example.net\nnameserver 192.0.2.53\nnameserver not-an-address\n"
        . "nameserver 2001:db8::53\nnameserver fe80::1%eth0\nnameserver 192.0.2.55\noptions ndots:2 timeout:3 attempts:4 rotate debug\n";

    expect(ResolvConf::parse($text, [], 53, null, null))->toEqual(new Config(
        [['192.0.2.53', 53], ['2001:db8::53', 53], ['fe80::1%eth0', 53]],
        ['corp.example', 'example.net'],
        2,
        3.0,
        4,
        true,
    ));
});

it('reads a file whose lines end in CRLF as it reads one whose lines end in LF', function (): void {
    $text = "# a comment\nsearch corp.example example.net\nnameserver 192.0.2.53\nnameserver 2001:db8::53\noptions ndots:2 timeout:3 attempts:4 rotate\n";

    expect(ResolvConf::parse(str_replace("\n", "\r\n", $text), [], 53, null, null))->toEqual(ResolvConf::parse($text, [], 53, null, null))
        ->and(ResolvConf::parse(str_replace("\n", "\r\n", $text), [], 53, null, null))->toEqual(new Config([['192.0.2.53', 53], ['2001:db8::53', 53]], ['corp.example', 'example.net'], 2, 3.0, 4, true));
});

it('takes the last of search and domain', function (): void {
    expect(ResolvConf::parse("search a.example\ndomain old.example\n", [], 53, null, null)->search)->toBe(['old.example'])
        ->and(ResolvConf::parse("domain old.example\nsearch a.example b.example\n", [], 53, null, null)->search)->toBe(['a.example', 'b.example']);
});

it('lets LOCALDOMAIN replace the search list', function (): void {
    expect(ResolvConf::parse("search x.example\n", ['LOCALDOMAIN' => "a.example\tb.example"], 53, null, null)->search)->toBe(['a.example', 'b.example'])
        ->and(ResolvConf::parse("search x.example\n", ['LOCALDOMAIN' => ''], 53, null, null)->search)->toBe(['x.example']);
});

it('reads RES_OPTIONS after the options of the file', function (): void {
    $config = ResolvConf::parse("options ndots:5 timeout:7 rotate\noptions attempts:3\n", ['RES_OPTIONS' => 'ndots:3 attempts:1'], 53, null, null);

    expect($config->ndots)->toBe(3)
        ->and($config->timeout)->toBe(7.0)
        ->and($config->attempts)->toBe(1)
        ->and($config->rotate)->toBeTrue();
});

it('caps the options and skips what it cannot read', function (): void {
    $config = ResolvConf::parse("options ndots:99 timeout:99 attempts:99 timeout:0 attempts:0 ndots:x timeout:\n", [], 53, null, null);

    expect($config->ndots)->toBe(15)->and($config->timeout)->toBe(30.0)->and($config->attempts)->toBe(5);
});

it('drops a search entry that is no name', function (): void {
    expect(ResolvConf::parse("search good.example bad_name! other.example\n", [], 53, null, null)->search)->toBe(['good.example', 'other.example']);
});

it('falls back to the loopback servers and the defaults', function (): void {
    expect(ResolvConf::parse('', [], 53, null, null))->toEqual(new Config([['127.0.0.1', 53], ['::1', 53]], [], 1, 5.0, 2, false))
        ->and(ResolvConf::parse("nameserver nope\n", [], 53, null, null)->servers)->toBe([['127.0.0.1', 53], ['::1', 53]]);
});

it('skips a nameserver line whose address the strict reading of a server refuses, as glibc skips a line it cannot read', function (string $address): void {
    expect(ResolvConf::parse("nameserver {$address}\nnameserver 192.0.2.1\n", [], 53, null, null)->servers)->toBe([['192.0.2.1', 53]]);
})->with([
    'a leading zero in an IPv4 octet' => '192.0.2.053',
    'a leading zero in the IPv4 part of an IPv6 address' => '::ffff:192.0.02.1',
    'a zone on an IPv4 address' => '192.0.2.1%eth0',
    'an empty zone' => 'fe80::1%',
    'a zone with a character outside the rule' => 'fe80::1%eth/0',
    'a zone over 32 characters' => 'fe80::1%' . str_repeat('a', 33),
    'too few IPv4 octets' => '192.0.2',
    'a port' => '192.0.2.1:53',
    'brackets' => '[2001:db8::1]',
]);

it('carries a port to every server', function (): void {
    expect(ResolvConf::parse("nameserver 192.0.2.1\nnameserver 2001:db8::1\n", [], 5353, null, null)->servers)->toBe([['192.0.2.1', 5353], ['2001:db8::1', 5353]]);
});

it('lets the arguments win over the file', function (): void {
    $config = ResolvConf::parse("options timeout:3 attempts:4\n", [], 53, 1.5, 1);

    expect($config->timeout)->toBe(1.5)->and($config->attempts)->toBe(1)
        ->and(ResolvConf::parse('', [], 53, 2, null)->timeout)->toBe(2.0);
});
