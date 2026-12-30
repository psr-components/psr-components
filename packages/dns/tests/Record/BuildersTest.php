<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Internal\Idn;
use PsrComponents\Dns\Internal\Malformed;
use PsrComponents\Dns\Internal\Records;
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
use PsrComponents\Dns\Type;

$digest = hex2bin('d2abde240d7cd3ee6b4b28c54df034b97983a1d16e8a410e4561cb106618e971');
$print = hex2bin('123456789abcdef67890123456789abcdef67890');
$hints = "\x20\x01\x0d\xb8" . str_repeat("\x00", 11) . "\x01\x20\x01\x0d\xb8" . str_repeat("\x00", 9) . "\x53\x00\x01";
$foo = "\x03foo\x07example\x03com\x00";

it('builds a record whose data reads back as the same record', function (RecordInterface $built, string $data): void {
    expect($built->data)->toBe($data)
        ->and(Records::from($built->name, $built->type, $built->ttl, $built->data))->toEqual($built);
})->with([
    'A' => [fn(): A => A::of('example.com', '192.0.2.1'), "\xc0\x00\x02\x01"],
    'AAAA' => [fn(): Aaaa => Aaaa::of('example.com', '2001:db8::1'), "\x20\x01\x0d\xb8" . str_repeat("\x00", 11) . "\x01"],
    'NS' => [fn(): Ns => Ns::of('example.com', 'ns1.example.com'), "\x03ns1\x07example\x03com\x00"],
    'CNAME' => [fn(): Cname => Cname::of('example.com', 'www.example.com'), "\x03www\x07example\x03com\x00"],
    'PTR' => [fn(): Ptr => Ptr::of('example.com', 'host.example.com'), "\x04host\x07example\x03com\x00"],
    'DNAME' => [fn(): Dname => Dname::of('example.com', 'example.net'), "\x07example\x03net\x00"],
    'MX' => [fn(): Mx => Mx::of('example.com', 10, 'mail.example.com', ttl: 60), "\x00\x0a\x04mail\x07example\x03com\x00"],
    'MX whose exchange is the root (RFC 7505)' => [fn(): Mx => Mx::of('example.com', 0, '.'), "\x00\x00\x00"],
    'TXT' => [fn(): Txt => Txt::of('example.com', ['hello', 'world']), "\x05hello\x05world"],
    'TXT of one string' => [fn(): Txt => Txt::of('example.com', 'v=spf1 -all'), "\x0bv=spf1 -all"],
    'TXT of one empty string' => [fn(): Txt => Txt::of('example.com', ''), "\x00"],
    'SOA' => [fn(): Soa => Soa::of('example.com', 'ns1.example.com', 'hostmaster.example.com', 2026122901, 7200, 3600, 1209600, 300), "\x03ns1\x07example\x03com\x00\x0ahostmaster\x07example\x03com\x00" . pack('N5', 2026122901, 7200, 3600, 1209600, 300)],
    'SOA with numbers that fill 32 bits' => [fn(): Soa => Soa::of('example.com', '.', '.', 4294967295, 4294967295, 4294967295, 4294967295, 4294967295), "\x00\x00" . str_repeat("\xff", 20)],
    'SRV' => [fn(): Srv => Srv::of('example.com', 10, 60, 5060, 'sip.example.com'), pack('n3', 10, 60, 5060) . "\x03sip\x07example\x03com\x00"],
    'NAPTR' => [fn(): Naptr => Naptr::of('example.com', 100, 10, 'S', 'SIP+D2U', replacement: '_sip._udp.example.com'), pack('n2', 100, 10) . "\x01S\x07SIP+D2U\x00\x04_sip\x04_udp\x07example\x03com\x00"],
    'NAPTR with a regexp' => [fn(): Naptr => Naptr::of('example.com', 1, 2, 'U', 'E2U+sip', '!a!b'), pack('n2', 1, 2) . "\x01U\x07E2U+sip\x04!a!b\x00"],
    'CAA' => [fn(): Caa => Caa::of('example.com', 'issue', 'ca1.example.net', critical: true), "\x80\x05issueca1.example.net"],
    'CAA that is not critical' => [fn(): Caa => Caa::of('example.com', 'issuewild', ';'), "\x00\x09issuewild;"],
    'CAA with an empty value' => [fn(): Caa => Caa::of('example.com', 'issue', ''), "\x00\x05issue"],
    'HTTPS in alias mode' => [fn(): Svcb => Svcb::https('example.com', 0, 'foo.example.com'), "\x00\x00" . $foo],
    'SVCB whose target is the root' => [fn(): Svcb => Svcb::of('example.com', 1), "\x00\x01\x00"],
    'SVCB with a port' => [fn(): Svcb => Svcb::of('example.com', 16, 'foo.example.com', port: 53), "\x00\x10" . $foo . "\x00\x03\x00\x02\x00\x35"],
    'SVCB with a key that has no argument' => [fn(): Svcb => Svcb::of('example.com', 1, 'foo.example.com', params: [667 => 'hello']), "\x00\x01" . $foo . "\x02\x9b\x00\x05hello"],
    'SVCB with two IPv6 hints' => [fn(): Svcb => Svcb::of('example.com', 1, 'foo.example.com', ipv6Hints: ['2001:db8::1', '2001:db8::53:1']), "\x00\x01" . $foo . "\x00\x06\x00\x20" . $hints],
    'SVCB with alpn, mandatory and a hint' => [fn(): Svcb => Svcb::of('example.com', 16, 'foo.example.org', alpn: ['h2', 'h3-19'], ipv4Hints: ['192.0.2.1'], params: [0 => "\x00\x01\x00\x04"]), "\x00\x10\x03foo\x07example\x03org\x00\x00\x00\x00\x04\x00\x01\x00\x04\x00\x01\x00\x09\x02h2\x05h3-19\x00\x04\x00\x04\xc0\x00\x02\x01"],
    'SVCB with no-default-alpn' => [fn(): Svcb => Svcb::of('example.com', 1, 'foo.example.com', alpn: ['h3'], defaultAlpn: false), "\x00\x01" . $foo . "\x00\x01\x00\x03\x02h3\x00\x02\x00\x00"],
    'HTTPS with ech and two IPv4 hints' => [fn(): Svcb => Svcb::https('example.com', 1, ipv4Hints: ['192.0.2.1', '198.51.100.2'], ech: "\xfe\x0d\x00\x00"), "\x00\x01\x00\x00\x04\x00\x08\xc0\x00\x02\x01\xc6\x33\x64\x02\x00\x05\x00\x04\xfe\x0d\x00\x00"],
    'HTTPS with an empty ech and the highest key' => [fn(): Svcb => Svcb::https('example.com', 1, ech: '', params: [65535 => '']), "\x00\x01\x00\x00\x05\x00\x00\xff\xff\x00\x00"],
    'HTTPS in alias mode with no-default-alpn and no alpn' => [fn(): Svcb => Svcb::https('example.com', 0, 'foo.example.com', defaultAlpn: false), "\x00\x00" . $foo . "\x00\x02\x00\x00"],
    'SVCB in alias mode with a mandatory key it does not have' => [fn(): Svcb => Svcb::of('example.com', 0, 'foo.example.com', params: [0 => "\x00\x7b"]), "\x00\x00" . $foo . "\x00\x00\x00\x02\x00\x7b"],
    'TLSA' => [fn(): Tlsa => Tlsa::of('example.com', 0, 0, 1, $digest), "\x00\x00\x01" . $digest],
    'SSHFP' => [fn(): Sshfp => Sshfp::of('example.com', 2, 1, $print), "\x02\x01" . $print],
    'a type with no class of its own' => [fn(): Raw => Raw::of('example.com', 99, "\x0bv=spf1 -all"), "\x0bv=spf1 -all"],
    'a type of the enum with no class of its own' => [fn(): Raw => Raw::of('example.com', Type::Ds, "\x00\x01\x08\x02"), "\x00\x01\x08\x02"],
    'a type with no class of its own and no data' => [fn(): Raw => Raw::of('example.com', 10, ''), ''],
]);

it('gives a record a TTL of 300 seconds when none is given', function (): void {
    expect(A::of('example.com', '192.0.2.1')->ttl)->toBe(300)
        ->and(Raw::of('example.com', 99, '')->ttl)->toBe(300)
        ->and(Svcb::https('example.com', 1)->ttl)->toBe(300);
});

it('takes any TTL the decoder reads', function (int $ttl): void {
    expect(A::of('example.com', '192.0.2.1', $ttl)->ttl)->toBe($ttl);
})->with([0, 2147483647]);

it('gives an SOA of two names the usual five numbers', function (): void {
    $soa = Soa::of('example.com', 'ns1.example.com', 'hostmaster.example.com');

    expect([$soa->serial, $soa->refresh, $soa->retry, $soa->expire, $soa->minimum])->toBe([1, 7200, 3600, 1209600, 3600]);
});

it('cuts one long string of a TXT record into strings of 255 bytes', function (): void {
    $txt = Txt::of('example.com', str_repeat('a', 255) . str_repeat('b', 45));

    expect($txt->strings)->toBe([str_repeat('a', 255), str_repeat('b', 45)])
        ->and($txt->text)->toBe(str_repeat('a', 255) . str_repeat('b', 45))
        ->and(Records::from('example.com', 16, 300, $txt->data))->toEqual($txt);
});

it('takes a list of strings of a TXT record as it is', function (): void {
    expect(Txt::of('example.com', ['a', '', str_repeat('c', 255)])->strings)->toBe(['a', '', str_repeat('c', 255)]);
});

it('gives a NAPTR record an empty regexp and the root as its replacement', function (): void {
    $naptr = Naptr::of('example.com', 100, 10, 'U', 'E2U+sip');

    expect([$naptr->regexp, $naptr->replacement])->toBe(['', '.']);
});

it('makes a CAA record that is not critical unless asked', function (): void {
    expect(Caa::of('example.com', 'issue', 'ca1.example.net')->critical)->toBeFalse();
});

it('makes an SVCB record of type 64 and an HTTPS record of type 65', function (): void {
    expect(Svcb::of('example.com', 1)->type)->toBe(64)
        ->and(Svcb::https('example.com', 1)->type)->toBe(65);
});

it('gives an SVCB record the owner as its target, the default alpn and no other parameter', function (): void {
    expect(get_object_vars(Svcb::https('example.com', 1)))->toBe([
        'name' => 'example.com',
        'type' => 65,
        'ttl' => 300,
        'data' => "\x00\x01\x00",
        'priority' => 1,
        'target' => '.',
        'alpn' => [],
        'defaultAlpn' => true,
        'port' => null,
        'ipv4Hints' => [],
        'ipv6Hints' => [],
        'ech' => null,
        'params' => [],
    ]);
});

it('keeps every key of an SVCB record in params, in increasing order', function (): void {
    expect(Svcb::of('example.com', 1, alpn: ['h2'], port: 443, params: [9 => 'b', 0 => "\x00\x03", 7 => 'a'])->params)->toBe([0 => "\x00\x03", 1 => "\x02h2", 3 => "\x01\xbb", 7 => 'a', 9 => 'b']);
});

it('writes names as the resolver checks them, keeping their letter case', function (): void {
    $mx = Mx::of('Example.COM.', 10, 'Mail.Example.COM.');

    expect([$mx->name, $mx->exchange, $mx->data])->toBe(['Example.COM', 'Mail.Example.COM', "\x00\x0a\x04Mail\x07Example\x03COM\x00"]);
});

it('converts a name outside ASCII as the resolver does', function (): void {
    Idn::$converter = static fn(string $name): string => 'xn--bcher-kva.example';

    expect(Cname::of('bücher.example', 'bücher.example')->name)->toBe('xn--bcher-kva.example')
        ->and(Cname::of('example.com', 'bücher.example')->target)->toBe('xn--bcher-kva.example');
});

it('writes an address in the form the decoder reads', function (): void {
    expect(Aaaa::of('example.com', '2001:DB8:0:0::1')->address)->toBe('2001:db8::1')
        ->and(Aaaa::of('example.com', '::ffff:192.0.2.1')->data)->toBe(str_repeat("\x00", 10) . "\xff\xff\xc0\x00\x02\x01")
        ->and(Svcb::of('example.com', 1, ipv6Hints: ['2001:DB8:0::53:1'])->ipv6Hints)->toBe(['2001:db8::53:1']);
});

it('refuses a value that cannot be written, naming the argument', function (Closure $build, string $option, string $reason): void {
    expect($build)->toThrow(static function (InvalidOption $exception) use ($option, $reason): void {
        expect($exception->option)->toBe($option)
            ->and($exception->reason)->toContain($reason);
    });
})->with([
    'an owner name with a space' => [static fn(): A => A::of('exa mple.com', '192.0.2.1'), 'name', 'is a name that has characters other than letters, digits, hyphens and underscores'],
    'an empty owner name' => [static fn(): Raw => Raw::of('', 99, ''), 'name', 'is a name that is empty'],
    'an exchange with an empty label' => [static fn(): Mx => Mx::of('example.com', 10, 'mail..example.com'), 'exchange', 'is a name that has an empty label'],
    'a host longer than 253 characters' => [static fn(): Ns => Ns::of('example.com', str_repeat('a.', 127) . 'a'), 'host', 'is a name that is longer than 253 characters'],
    'a PTR host with a label of 64 characters' => [static fn(): Ptr => Ptr::of('example.com', str_repeat('a', 64) . '.example'), 'host', 'label longer than 63 characters'],
    'an empty CNAME target' => [static fn(): Cname => Cname::of('example.com', ''), 'target', 'is a name that is empty'],
    'a DNAME target outside ASCII and no converter' => [static function (): Dname {
        Idn::$converter = false;

        return Dname::of('example.com', 'bücher.example');
    }, 'target', 'ext-intl'],
    'an SOA mailbox with an at sign' => [static fn(): Soa => Soa::of('example.com', 'ns1.example.com', 'hostmaster@example.com'), 'mailbox', 'is a name that'],
    'an SOA primary with a space' => [static fn(): Soa => Soa::of('example.com', 'ns 1.example.com', 'hostmaster.example.com'), 'primary', 'is a name that'],
    'an SRV target with a space' => [static fn(): Srv => Srv::of('example.com', 1, 2, 3, 'sip .example.com'), 'target', 'is a name that'],
    'a NAPTR replacement with a space' => [static fn(): Naptr => Naptr::of('example.com', 1, 2, 'U', 'E2U+sip', replacement: 'a b'), 'replacement', 'is a name that'],
    'an SVCB target with a space' => [static fn(): Svcb => Svcb::of('example.com', 1, 'a b'), 'target', 'is a name that'],
    'an IPv6 address in an A record' => [static fn(): A => A::of('example.com', '2001:db8::1'), 'address', 'is 2001:db8::1, which is not an IPv4 address'],
    'an IPv4 address in an AAAA record' => [static fn(): Aaaa => Aaaa::of('example.com', '192.0.2.1'), 'address', 'is 192.0.2.1, which is not an IPv6 address'],
    'an A record of a name' => [static fn(): A => A::of('example.com', 'localhost'), 'address', 'is localhost, which is not an IPv4 address'],
    'an IPv4 address with a leading zero' => [static fn(): A => A::of('example.com', '192.0.2.01'), 'address', 'not an IPv4 address'],
    'an IPv6 address with a zone' => [static fn(): Aaaa => Aaaa::of('example.com', 'fe80::1%en0'), 'address', 'not an IPv6 address'],
    'an IPv6 address of three colons' => [static fn(): Aaaa => Aaaa::of('example.com', ':::'), 'address', 'not an IPv6 address'],
    'an IPv4 address of three numbers' => [static fn(): A => A::of('example.com', '192.0.2'), 'address', 'not an IPv4 address'],
    'an IPv6 hint among the IPv4 hints' => [static fn(): Svcb => Svcb::of('example.com', 1, ipv4Hints: ['192.0.2.1', '2001:db8::1']), 'ipv4Hints', 'has 2001:db8::1, which is not an IPv4 address'],
    'an IPv4 hint among the IPv6 hints' => [static fn(): Svcb => Svcb::of('example.com', 1, ipv6Hints: ['192.0.2.1']), 'ipv6Hints', 'has 192.0.2.1, which is not an IPv6 address'],
    'a TTL below zero' => [static fn(): A => A::of('example.com', '192.0.2.1', -1), 'ttl', 'is -1, outside 0 to 2,147,483,647'],
    'a TTL past 31 bits (RFC 2181, 8)' => [static fn(): A => A::of('example.com', '192.0.2.1', 2147483648), 'ttl', 'is 2147483648, outside 0 to 2,147,483,647'],
    'an MX preference past 16 bits' => [static fn(): Mx => Mx::of('example.com', 65536, 'mail.example.com'), 'preference', 'is 65536, outside 0 to 65,535'],
    'an MX preference below zero' => [static fn(): Mx => Mx::of('example.com', -1, 'mail.example.com'), 'preference', 'is -1, outside 0 to 65,535'],
    'an SRV priority past 16 bits' => [static fn(): Srv => Srv::of('example.com', 65536, 2, 3, 'sip.example.com'), 'priority', 'outside 0 to 65,535'],
    'an SRV weight past 16 bits' => [static fn(): Srv => Srv::of('example.com', 1, 65536, 3, 'sip.example.com'), 'weight', 'outside 0 to 65,535'],
    'an SRV port past 16 bits' => [static fn(): Srv => Srv::of('example.com', 1, 2, 65536, 'sip.example.com'), 'port', 'outside 0 to 65,535'],
    'a NAPTR order past 16 bits' => [static fn(): Naptr => Naptr::of('example.com', 65536, 2, 'U', 'E2U+sip'), 'order', 'outside 0 to 65,535'],
    'a NAPTR preference below zero' => [static fn(): Naptr => Naptr::of('example.com', 1, -1, 'U', 'E2U+sip'), 'preference', 'outside 0 to 65,535'],
    'an SOA serial past 32 bits' => [static fn(): Soa => Soa::of('example.com', 'ns1.example.com', 'hostmaster.example.com', 4294967296), 'serial', 'is 4294967296, outside 0 to 4,294,967,295'],
    'an SOA refresh below zero' => [static fn(): Soa => Soa::of('example.com', 'ns1.example.com', 'hostmaster.example.com', refresh: -1), 'refresh', 'outside 0 to 4,294,967,295'],
    'an SOA retry past 32 bits' => [static fn(): Soa => Soa::of('example.com', 'ns1.example.com', 'hostmaster.example.com', retry: 4294967296), 'retry', 'outside 0 to 4,294,967,295'],
    'an SOA expire past 32 bits' => [static fn(): Soa => Soa::of('example.com', 'ns1.example.com', 'hostmaster.example.com', expire: 4294967296), 'expire', 'outside 0 to 4,294,967,295'],
    'an SOA minimum past 32 bits' => [static fn(): Soa => Soa::of('example.com', 'ns1.example.com', 'hostmaster.example.com', minimum: 4294967296), 'minimum', 'outside 0 to 4,294,967,295'],
    'a TLSA usage past 8 bits' => [static fn(): Tlsa => Tlsa::of('example.com', 256, 0, 1, 'x'), 'usage', 'is 256, outside 0 to 255'],
    'a TLSA selector past 8 bits' => [static fn(): Tlsa => Tlsa::of('example.com', 3, 256, 1, 'x'), 'selector', 'outside 0 to 255'],
    'a TLSA matching type below zero' => [static fn(): Tlsa => Tlsa::of('example.com', 3, 1, -1, 'x'), 'matching', 'outside 0 to 255'],
    'an SSHFP algorithm below zero' => [static fn(): Sshfp => Sshfp::of('example.com', -1, 1, 'x'), 'algorithm', 'outside 0 to 255'],
    'an SSHFP fingerprint type past 8 bits' => [static fn(): Sshfp => Sshfp::of('example.com', 4, 256, 'x'), 'fingerprintType', 'outside 0 to 255'],
    'an SVCB priority past 16 bits' => [static fn(): Svcb => Svcb::of('example.com', 65536), 'priority', 'outside 0 to 65,535'],
    'an SVCB port past 16 bits' => [static fn(): Svcb => Svcb::of('example.com', 1, port: 65536), 'port', 'outside 0 to 65,535'],
    'an SVCB key past 16 bits' => [static fn(): Svcb => Svcb::of('example.com', 1, params: [65536 => '']), 'params', 'has key 65536, outside 0 to 65,535'],
    'an SVCB key below zero' => [static fn(): Svcb => Svcb::of('example.com', 1, params: [-1 => '']), 'params', 'has key -1, outside 0 to 65,535'],
    'a type past 16 bits' => [static fn(): Raw => Raw::of('example.com', 65536, ''), 'type', 'is 65536, outside 0 to 65,535'],
    'a TXT string over 255 bytes in a list' => [static fn(): Txt => Txt::of('example.com', ['a', str_repeat('b', 256)]), 'strings', 'has a string longer than 255 bytes'],
    'a TXT record of no strings' => [static fn(): Txt => Txt::of('example.com', []), 'strings', 'is an empty list'],
    'a TXT list with a number among its strings' => [static fn(): Txt => Txt::of('example.com', ['a', 1]), 'strings', 'has a member that is not a string'],
    'a TXT list with a list among its strings' => [static fn(): Txt => Txt::of('example.com', ['a', ['b']]), 'strings', 'has a member that is not a string'],
    'a TXT list with null among its strings' => [static fn(): Txt => Txt::of('example.com', [null, 'a']), 'strings', 'has a member that is not a string'],
    'a protocol over 255 bytes' => [static fn(): Svcb => Svcb::of('example.com', 1, alpn: ['h2', str_repeat('h', 256)]), 'alpn', 'has a protocol that is empty or longer than 255 bytes'],
    'a protocol that is a number' => [static fn(): Svcb => Svcb::of('example.com', 1, alpn: ['h2', 3]), 'alpn', 'has a protocol that is not a string'],
    'a protocol that is null' => [static fn(): Svcb => Svcb::https('example.com', 1, alpn: [null]), 'alpn', 'has a protocol that is not a string'],
    'a parameter that is a number' => [static fn(): Svcb => Svcb::of('example.com', 1, params: [667 => 5]), 'params', 'has a value for key 667 that is not a string'],
    'a parameter that is a list' => [static fn(): Svcb => Svcb::https('example.com', 1, params: [667 => ['a']]), 'params', 'has a value for key 667 that is not a string'],
    'a parameter under a string key' => [static fn(): Svcb => Svcb::of('example.com', 1, params: ['alpn' => 'x']), 'params', 'has a key that is not an integer'],
    'an empty protocol' => [static fn(): Svcb => Svcb::of('example.com', 1, alpn: ['']), 'alpn', 'has a protocol that is empty or longer than 255 bytes'],
    'NAPTR flags over 255 bytes' => [static fn(): Naptr => Naptr::of('example.com', 1, 2, str_repeat('U', 256), 'E2U+sip'), 'flags', 'is longer than 255 bytes'],
    'NAPTR services over 255 bytes' => [static fn(): Naptr => Naptr::of('example.com', 1, 2, 'U', str_repeat('s', 256)), 'services', 'is longer than 255 bytes'],
    'a NAPTR regexp over 255 bytes' => [static fn(): Naptr => Naptr::of('example.com', 1, 2, 'U', 'E2U+sip', str_repeat('!', 256)), 'regexp', 'is longer than 255 bytes'],
    'a CAA tag over 255 bytes' => [static fn(): Caa => Caa::of('example.com', str_repeat('t', 256), ''), 'tag', 'is longer than 255 bytes'],
    'an empty CAA tag' => [static fn(): Caa => Caa::of('example.com', '', 'ca1.example.net'), 'tag', 'is empty'],
    'alpn given both ways' => [static fn(): Svcb => Svcb::of('example.com', 1, params: [1 => "\x02h2"]), 'params', 'has key 1, which the alpn argument sets'],
    'no-default-alpn given both ways' => [static fn(): Svcb => Svcb::of('example.com', 1, alpn: ['h2'], params: [2 => '']), 'params', 'has key 2, which the defaultAlpn argument sets'],
    'a port given both ways' => [static fn(): Svcb => Svcb::of('example.com', 1, port: 53, params: [3 => "\x00\x35"]), 'params', 'has key 3, which the port argument sets'],
    'IPv4 hints given both ways' => [static fn(): Svcb => Svcb::of('example.com', 1, params: [4 => "\xc0\x00\x02\x01"]), 'params', 'has key 4, which the ipv4Hints argument sets'],
    'ech given both ways' => [static fn(): Svcb => Svcb::https('example.com', 1, params: [5 => '']), 'params', 'has key 5, which the ech argument sets'],
    'IPv6 hints given both ways' => [static fn(): Svcb => Svcb::of('example.com', 1, params: [6 => '']), 'params', 'has key 6, which the ipv6Hints argument sets'],
    'no-default-alpn and no alpn in service form' => [static fn(): Svcb => Svcb::of('example.com', 1, defaultAlpn: false), 'defaultAlpn', 'is false with no alpn beside it'],
    'a mandatory key it does not have in service form' => [static fn(): Svcb => Svcb::of('example.com', 1, params: [0 => "\x00\x7b"]), 'params', 'does not name keys the record has, each once and in increasing order'],
    'mandatory in its own list in service form' => [static fn(): Svcb => Svcb::https('example.com', 1, params: [0 => "\x00\x00"]), 'params', 'does not name keys the record has'],
    'mandatory keys out of order in service form' => [static fn(): Svcb => Svcb::of('example.com', 1, port: 53, ipv4Hints: ['192.0.2.1'], params: [0 => "\x00\x04\x00\x03"]), 'params', 'does not name keys the record has'],
    'an empty mandatory list in alias form' => [static fn(): Svcb => Svcb::of('example.com', 0, 'foo.example.com', params: [0 => '']), 'params', 'has a mandatory list, key 0, that is not whole keys'],
    'half a mandatory key in alias form' => [static fn(): Svcb => Svcb::of('example.com', 0, 'foo.example.com', params: [0 => "\x00\x03\x00"]), 'params', 'has a mandatory list, key 0, that is not whole keys'],
    'raw data over 65,535 bytes' => [static fn(): Raw => Raw::of('example.com', 99, str_repeat("\x00", 65536)), 'data', 'makes the data longer than 65,535 bytes'],
    'TXT strings over 65,535 bytes' => [static fn(): Txt => Txt::of('example.com', str_repeat('a', 65280)), 'strings', 'makes the data longer than 65,535 bytes'],
    'a CAA value over 65,535 bytes' => [static fn(): Caa => Caa::of('example.com', 'issue', str_repeat('a', 65529)), 'value', 'makes the data longer than 65,535 bytes'],
    'a TLSA certificate over 65,535 bytes' => [static fn(): Tlsa => Tlsa::of('example.com', 3, 1, 1, str_repeat("\x00", 65533)), 'certificate', 'makes the data longer than 65,535 bytes'],
    'an SSHFP fingerprint over 65,535 bytes' => [static fn(): Sshfp => Sshfp::of('example.com', 4, 2, str_repeat("\x00", 65534)), 'fingerprint', 'makes the data longer than 65,535 bytes'],
    'an ech over 65,535 bytes' => [static fn(): Svcb => Svcb::https('example.com', 1, alpn: ['h2'], ech: str_repeat("\x00", 65536)), 'ech', 'makes the data longer than 65,535 bytes'],
    'SVCB parameters that together run over 65,535 bytes' => [static fn(): Svcb => Svcb::of('example.com', 1, ech: str_repeat("\x00", 30000), params: [7 => str_repeat("\x00", 20000), 8 => str_repeat("\x00", 40000)]), 'params', 'makes the data longer than 65,535 bytes'],
]);

it('takes data that just fits', function (): void {
    expect(\strlen(Raw::of('example.com', 99, str_repeat("\x00", 65535))->data))->toBe(65535)
        ->and(\strlen(Txt::of('example.com', str_repeat('a', 65279))->data))->toBe(65535);
});

it('says how a wrong value is fixed', function (): void {
    expect(static fn(): Mx => Mx::of('example.com', 65536, 'mail.example.com'))->toThrow(InvalidOption::class, 'The preference option is wrong: it is 65536, outside 0 to 65,535. Fix the argument and try again.');
});

it('refuses a raw record of a type that has a class, naming the class', function (Type|int $type, string $class): void {
    expect(static fn(): Raw => Raw::of('example.com', $type, ''))->toThrow(static function (InvalidOption $exception) use ($class): void {
        expect($exception->option)->toBe('type')
            ->and($exception->reason)->toContain($class);
    });
})->with([
    'A' => [Type::A, A::class],
    'NS' => [2, Ns::class],
    'CNAME' => [Type::Cname, Cname::class],
    'SOA' => [6, Soa::class],
    'PTR' => [12, Ptr::class],
    'MX' => [Type::Mx, Mx::class],
    'TXT' => [16, Txt::class],
    'AAAA' => [28, Aaaa::class],
    'SRV' => [33, Srv::class],
    'NAPTR' => [35, Naptr::class],
    'DNAME' => [39, Dname::class],
    'SSHFP' => [44, Sshfp::class],
    'TLSA' => [52, Tlsa::class],
    'SVCB' => [64, Svcb::class],
    'HTTPS' => [Type::Https, Svcb::class],
    'CAA' => [257, Caa::class],
]);

it('refuses as raw exactly the types that Records reads into a class of their own, across all 65,536', function (): void {
    $refused = [];
    $typed = [];

    foreach (range(0, 65_535) as $type) {
        try {
            Raw::of('example.com', $type, '');
        } catch (InvalidOption) {
            $refused[] = $type;
        }

        try {
            if (!Records::from('example.com', $type, 300, '') instanceof Raw) {
                $typed[] = $type;
            }
        } catch (Malformed) {
            $typed[] = $type;
        }
    }

    expect($refused)->toBe($typed)->and($typed)->toHaveCount(16);
});
