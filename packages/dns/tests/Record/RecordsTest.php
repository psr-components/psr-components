<?php

declare(strict_types=1);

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

$svcb = ['alpn' => [], 'defaultAlpn' => true, 'port' => null, 'ipv4Hints' => [], 'ipv6Hints' => [], 'ech' => null, 'params' => []];
$digest = hex2bin('d2abde240d7cd3ee6b4b28c54df034b97983a1d16e8a410e4561cb106618e971');
$print = hex2bin('123456789abcdef67890123456789abcdef67890');
$hints = "\x20\x01\x0d\xb8" . str_repeat("\x00", 11) . "\x01\x20\x01\x0d\xb8" . str_repeat("\x00", 9) . "\x53\x00\x01";
$foo = "\x03foo\x07example\x03com\x00";

it('reads each record type from its data', function (int $type, string $rdata, string $class, array $own): void {
    $record = Records::from('example.com', $type, 300, $rdata);

    expect($record)->toBeInstanceOf($class)
        ->and(get_object_vars($record))->toBe(['name' => 'example.com', 'type' => $type, 'ttl' => 300, 'data' => $rdata, ...$own]);
})->with([
    'A' => [1, "\xc0\x00\x02\x01", A::class, ['address' => '192.0.2.1']],
    'AAAA' => [28, "\x20\x01\x0d\xb8" . str_repeat("\x00", 11) . "\x01", Aaaa::class, ['address' => '2001:db8::1']],
    'NS' => [2, "\x03ns1\x07example\x03com\x00", Ns::class, ['host' => 'ns1.example.com']],
    'CNAME' => [5, "\x03www\x07example\x03com\x00", Cname::class, ['target' => 'www.example.com']],
    'PTR' => [12, "\x04host\x07example\x03com\x00", Ptr::class, ['host' => 'host.example.com']],
    'DNAME' => [39, "\x07example\x03net\x00", Dname::class, ['target' => 'example.net']],
    'MX' => [15, "\x00\x0a\x04mail\x07example\x03com\x00", Mx::class, ['preference' => 10, 'exchange' => 'mail.example.com']],
    'TXT' => [16, "\x05hello\x05world", Txt::class, ['strings' => ['hello', 'world'], 'text' => 'helloworld']],
    'TXT with one empty string' => [16, "\x00", Txt::class, ['strings' => [''], 'text' => '']],
    'SOA' => [6, "\x03ns1\x07example\x03com\x00\x0ahostmaster\x07example\x03com\x00" . pack('N5', 2026122901, 7200, 3600, 1209600, 300), Soa::class, ['primary' => 'ns1.example.com', 'mailbox' => 'hostmaster.example.com', 'serial' => 2026122901, 'refresh' => 7200, 'retry' => 3600, 'expire' => 1209600, 'minimum' => 300]],
    'SOA with numbers that fill 32 bits' => [6, "\x00\x00" . str_repeat("\xff", 20), Soa::class, ['primary' => '.', 'mailbox' => '.', 'serial' => 4294967295, 'refresh' => 4294967295, 'retry' => 4294967295, 'expire' => 4294967295, 'minimum' => 4294967295]],
    'SRV' => [33, pack('n3', 10, 60, 5060) . "\x03sip\x07example\x03com\x00", Srv::class, ['priority' => 10, 'weight' => 60, 'port' => 5060, 'target' => 'sip.example.com']],
    'NAPTR' => [35, pack('n2', 100, 10) . "\x01S\x07SIP+D2U\x00\x04_sip\x04_udp\x07example\x03com\x00", Naptr::class, ['order' => 100, 'preference' => 10, 'flags' => 'S', 'services' => 'SIP+D2U', 'regexp' => '', 'replacement' => '_sip._udp.example.com']],
    'CAA' => [257, "\x80\x05issueca1.example.net", Caa::class, ['critical' => true, 'tag' => 'issue', 'value' => 'ca1.example.net']],
    'CAA that is not critical' => [257, "\x00\x09issuewild;", Caa::class, ['critical' => false, 'tag' => 'issuewild', 'value' => ';']],
    'CAA with an empty value' => [257, "\x01\x05issue", Caa::class, ['critical' => false, 'tag' => 'issue', 'value' => '']],
    'HTTPS in alias mode (RFC 9460, D.1)' => [65, "\x00\x00" . $foo, Svcb::class, ['priority' => 0, 'target' => 'foo.example.com', ...$svcb]],
    'SVCB whose target is the root (RFC 9460, D.2, figure 3)' => [64, "\x00\x01\x00", Svcb::class, ['priority' => 1, 'target' => '.', ...$svcb]],
    'SVCB with a port (RFC 9460, D.2)' => [64, "\x00\x10" . $foo . "\x00\x03\x00\x02\x00\x35", Svcb::class, ['priority' => 16, 'target' => 'foo.example.com', ...$svcb, 'port' => 53, 'params' => [3 => "\x00\x35"]]],
    'SVCB with a key that has no property (RFC 9460, D.2, figure 5)' => [64, "\x00\x01" . $foo . "\x02\x9b\x00\x05hello", Svcb::class, ['priority' => 1, 'target' => 'foo.example.com', ...$svcb, 'params' => [667 => 'hello']]],
    'SVCB with two IPv6 hints (RFC 9460, D.2, figure 7)' => [64, "\x00\x01" . $foo . "\x00\x06\x00\x20" . $hints, Svcb::class, ['priority' => 1, 'target' => 'foo.example.com', ...$svcb, 'ipv6Hints' => ['2001:db8::1', '2001:db8::53:1'], 'params' => [6 => $hints]]],
    'SVCB with alpn, mandatory and a hint (RFC 9460, D.2)' => [64, "\x00\x10\x03foo\x07example\x03org\x00\x00\x00\x00\x04\x00\x01\x00\x04\x00\x01\x00\x09\x02h2\x05h3-19\x00\x04\x00\x04\xc0\x00\x02\x01", Svcb::class, ['priority' => 16, 'target' => 'foo.example.org', ...$svcb, 'alpn' => ['h2', 'h3-19'], 'ipv4Hints' => ['192.0.2.1'], 'params' => [0 => "\x00\x01\x00\x04", 1 => "\x02h2\x05h3-19", 4 => "\xc0\x00\x02\x01"]]],
    'SVCB with no-default-alpn' => [64, "\x00\x01" . $foo . "\x00\x01\x00\x03\x02h3\x00\x02\x00\x00", Svcb::class, ['priority' => 1, 'target' => 'foo.example.com', ...$svcb, 'alpn' => ['h3'], 'defaultAlpn' => false, 'params' => [1 => "\x02h3", 2 => '']]],
    'HTTPS with ech and two IPv4 hints' => [65, "\x00\x01\x00\x00\x04\x00\x08\xc0\x00\x02\x01\xc6\x33\x64\x02\x00\x05\x00\x04\xfe\x0d\x00\x00", Svcb::class, ['priority' => 1, 'target' => '.', ...$svcb, 'ipv4Hints' => ['192.0.2.1', '198.51.100.2'], 'ech' => "\xfe\x0d\x00\x00", 'params' => [4 => "\xc0\x00\x02\x01\xc6\x33\x64\x02", 5 => "\xfe\x0d\x00\x00"]]],
    'HTTPS with an empty ech and the highest key' => [65, "\x00\x01\x00\x00\x05\x00\x00\xff\xff\x00\x00", Svcb::class, ['priority' => 1, 'target' => '.', ...$svcb, 'ech' => '', 'params' => [5 => '', 65535 => '']]],
    'TLSA (RFC 6698, 2.3)' => [52, "\x00\x00\x01" . $digest, Tlsa::class, ['usage' => 0, 'selector' => 0, 'matching' => 1, 'certificate' => $digest]],
    'SSHFP (RFC 4255, 3.2)' => [44, "\x02\x01" . $print, Sshfp::class, ['algorithm' => 2, 'fingerprintType' => 1, 'fingerprint' => $print]],
    'a type with no class of its own' => [99, "\x0bv=spf1 -all", Raw::class, []],
    'a type with no class of its own and no data' => [10, '', Raw::class, []],
    'OPT outside a message' => [41, "\x00\x0a\x00\x00", Raw::class, []],
]);

it('writes names out in full for a record read from inside a message', function (int $type, string $rdata, string $data, array $own): void {
    $message = "\x07example\x03com\x00" . $rdata . 'the next record';
    $record = Records::at('example.com', $type, 60, $message, 13, \strlen($rdata));

    expect(get_object_vars($record))->toBe(['name' => 'example.com', 'type' => $type, 'ttl' => 60, 'data' => $data, ...$own])
        ->and($record)->toEqual(Records::from('example.com', $type, 60, $data));
})->with([
    'NS' => [2, "\x03ns1\xc0\x00", "\x03ns1\x07example\x03com\x00", ['host' => 'ns1.example.com']],
    'CNAME' => [5, "\x03www\xc0\x00", "\x03www\x07example\x03com\x00", ['target' => 'www.example.com']],
    'PTR' => [12, "\xc0\x00", "\x07example\x03com\x00", ['host' => 'example.com']],
    'DNAME' => [39, "\xc0\x08", "\x03com\x00", ['target' => 'com']],
    'MX' => [15, "\x00\x0a\x04mail\xc0\x00", "\x00\x0a\x04mail\x07example\x03com\x00", ['preference' => 10, 'exchange' => 'mail.example.com']],
    'SOA whose mailbox points into its own primary' => [6, "\x03ns1\xc0\x00\x0ahostmaster\xc0\x0d" . pack('N5', 7, 6, 5, 4, 3), "\x03ns1\x07example\x03com\x00\x0ahostmaster\x03ns1\x07example\x03com\x00" . pack('N5', 7, 6, 5, 4, 3), ['primary' => 'ns1.example.com', 'mailbox' => 'hostmaster.ns1.example.com', 'serial' => 7, 'refresh' => 6, 'retry' => 5, 'expire' => 4, 'minimum' => 3]],
    'SRV' => [33, pack('n3', 1, 2, 443) . "\xc0\x00", pack('n3', 1, 2, 443) . "\x07example\x03com\x00", ['priority' => 1, 'weight' => 2, 'port' => 443, 'target' => 'example.com']],
    'NAPTR' => [35, pack('n2', 1, 2) . "\x01U\x07E2U+sip\x04!a!b\xc0\x00", pack('n2', 1, 2) . "\x01U\x07E2U+sip\x04!a!b\x07example\x03com\x00", ['order' => 1, 'preference' => 2, 'flags' => 'U', 'services' => 'E2U+sip', 'regexp' => '!a!b', 'replacement' => 'example.com']],
    'SVCB' => [64, "\x00\x01\x03foo\xc0\x00\x00\x03\x00\x02\x01\xbb", "\x00\x01\x03foo\x07example\x03com\x00\x00\x03\x00\x02\x01\xbb", ['priority' => 1, 'target' => 'foo.example.com', 'alpn' => [], 'defaultAlpn' => true, 'port' => 443, 'ipv4Hints' => [], 'ipv6Hints' => [], 'ech' => null, 'params' => [3 => "\x01\xbb"]]],
    'A, whose data has no name' => [1, "\xc0\x00\x02\x01", "\xc0\x00\x02\x01", ['address' => '192.0.2.1']],
    'AAAA, whose data has no name' => [28, "\xc0\x00" . str_repeat("\x00", 13) . "\x01", "\xc0\x00" . str_repeat("\x00", 13) . "\x01", ['address' => 'c000::1']],
    'TXT, whose data has no name' => [16, "\x02\xc0\x00", "\x02\xc0\x00", ['strings' => ["\xc0\x00"], 'text' => "\xc0\x00"]],
    'CAA, whose data has no name' => [257, "\x00\x01a\xc0\x00", "\x00\x01a\xc0\x00", ['critical' => false, 'tag' => 'a', 'value' => "\xc0\x00"]],
    'TLSA, whose data has no name' => [52, "\x03\x01\x01\xc0\x00", "\x03\x01\x01\xc0\x00", ['usage' => 3, 'selector' => 1, 'matching' => 1, 'certificate' => "\xc0\x00"]],
    'SSHFP, whose data has no name' => [44, "\x04\x02\xc0\x00", "\x04\x02\xc0\x00", ['algorithm' => 4, 'fingerprintType' => 2, 'fingerprint' => "\xc0\x00"]],
    'a type with no class of its own' => [99, "\xc0\x00", "\xc0\x00", []],
]);

it('refuses data that does not fit its type', function (int $type, string $rdata, string $what): void {
    expect(static fn(): RecordInterface => Records::from('example.com', $type, 300, $rdata))->toThrow(Malformed::class, $what);
})->with([
    'A cut by one byte' => [1, "\xc0\x00\x02", 'an A record is not 4 bytes long'],
    'A with one byte too many' => [1, "\xc0\x00\x02\x01\x00", 'an A record is not 4 bytes long'],
    'A with no data' => [1, '', 'an A record is not 4 bytes long'],
    'AAAA cut by one byte' => [28, str_repeat("\x00", 15), 'an AAAA record is not 16 bytes long'],
    'AAAA with one byte too many' => [28, str_repeat("\x00", 17), 'an AAAA record is not 16 bytes long'],
    'NS cut by one byte' => [2, "\x03ns1\x07example\x03com", 'a name runs past the end'],
    'NS with one byte too many' => [2, "\x03ns1\x07example\x03com\x00\x00", 'the data of an NS record is not one name'],
    'CNAME cut by one byte' => [5, "\x03www\x07example\x03com", 'a name runs past the end'],
    'CNAME with one byte too many' => [5, "\x03www\x07example\x03com\x00\x00", 'the data of a CNAME record is not one name'],
    'CNAME with no data' => [5, '', 'a name runs past the end'],
    'CNAME that points at itself' => [5, "\xc0\x00", 'does not point back'],
    'PTR cut by one byte' => [12, "\x04host\x07example\x03com", 'a name runs past the end'],
    'PTR with one byte too many' => [12, "\x04host\x07example\x03com\x00\x00", 'the data of a PTR record is not one name'],
    'DNAME cut by one byte' => [39, "\x07example\x03net", 'a name runs past the end'],
    'DNAME with one byte too many' => [39, "\x07example\x03net\x00\x00", 'the data of a DNAME record is not one name'],
    'MX cut by one byte' => [15, "\x00\x0a\x04mail\x07example\x03com", 'a name runs past the end'],
    'MX with one byte too many' => [15, "\x00\x0a\x04mail\x07example\x03com\x00\x00", 'the data of an MX record is not a preference and one name'],
    'MX with half a preference' => [15, "\x00", 'a name runs past the end'],
    'MX with no exchange' => [15, "\x00\x0a", 'a name runs past the end'],
    'TXT with no data' => [16, '', 'a TXT record has no strings'],
    'TXT cut by one byte' => [16, "\x05hello\x05worl", 'a string of a TXT record runs past its data'],
    'TXT with a length and nothing after it' => [16, "\x05hello\x01", 'a string of a TXT record runs past its data'],
    'SOA cut by one byte' => [6, "\x03ns1\x00\x04host\x00" . str_repeat("\x00", 19), 'the data of an SOA record is not two names and five numbers'],
    'SOA with one byte too many' => [6, "\x03ns1\x00\x04host\x00" . str_repeat("\x00", 21), 'the data of an SOA record is not two names and five numbers'],
    'SOA with one name' => [6, "\x03ns1\x00", 'a name runs past the end'],
    'SOA with no numbers' => [6, "\x03ns1\x00\x04host\x00", 'the data of an SOA record is not two names and five numbers'],
    'SRV cut by one byte' => [33, pack('n3', 10, 60, 5060) . "\x03sip\x07example\x03com", 'a name runs past the end'],
    'SRV with one byte too many' => [33, pack('n3', 10, 60, 5060) . "\x03sip\x00\x00", 'the data of an SRV record is not three numbers and one name'],
    'SRV with two numbers' => [33, pack('n2', 10, 60), 'a name runs past the end'],
    'NAPTR cut by one byte' => [35, pack('n2', 100, 10) . "\x01S\x07SIP+D2U\x00\x04_sip\x03com", 'a name runs past the end'],
    'NAPTR with one byte too many' => [35, pack('n2', 100, 10) . "\x01S\x07SIP+D2U\x00\x00\x00", 'the data of a NAPTR record is not two numbers, three strings and one name'],
    'NAPTR with one number' => [35, "\x00\x64\x00", 'a string of a NAPTR record runs past its data'],
    'NAPTR with flags that run past its data' => [35, pack('n2', 100, 10) . "\x05S", 'a string of a NAPTR record runs past its data'],
    'NAPTR with no services' => [35, pack('n2', 100, 10) . "\x01S", 'a string of a NAPTR record runs past its data'],
    'NAPTR with a regexp that runs past its data' => [35, pack('n2', 100, 10) . "\x01S\x07SIP+D2U\x09!", 'a string of a NAPTR record runs past its data'],
    'NAPTR with a regexp cut by one byte' => [35, pack('n2', 100, 10) . "\x00\x00\x01", 'a string of a NAPTR record runs past its data'],
    'NAPTR with no replacement' => [35, pack('n2', 100, 10) . "\x01S\x07SIP+D2U\x00", 'a name runs past the end'],
    'CAA with no data' => [257, '', 'the data of a CAA record is not flags, a tag and a value'],
    'CAA with flags alone' => [257, "\x80", 'the data of a CAA record is not flags, a tag and a value'],
    'CAA with an empty tag' => [257, "\x80\x00", 'the data of a CAA record is not flags, a tag and a value'],
    'CAA with a tag cut by one byte' => [257, "\x80\x05issu", 'the data of a CAA record is not flags, a tag and a value'],
    'SVCB with half a priority' => [64, "\x00", 'a name runs past the end'],
    'SVCB with no target' => [64, "\x00\x01", 'a name runs past the end'],
    'SVCB with a target cut by one byte' => [64, "\x00\x01\x03foo", 'a name runs past the end'],
    'SVCB with half a key' => [64, "\x00\x01\x00\x00", 'a parameter of an SVCB record runs past its data'],
    'SVCB with a key and no length' => [64, "\x00\x01\x00\x00\x03", 'a parameter of an SVCB record runs past its data'],
    'SVCB with a key and half a length' => [64, "\x00\x01\x00\x00\x03\x00", 'a parameter of an SVCB record runs past its data'],
    'SVCB with a value cut by one byte' => [64, "\x00\x01\x00\x00\x03\x00\x02\x00", 'a parameter of an SVCB record runs past its data'],
    'SVCB with keys out of order' => [64, "\x00\x01\x00\x00\x03\x00\x02\x00\x35\x00\x01\x00\x03\x02h2", 'the keys of an SVCB record do not strictly increase'],
    'SVCB with a key twice (RFC 9460, D.3, figure 11)' => [64, "\x00\x01\x00\x00\x7b\x00\x03abc\x00\x7b\x00\x03def", 'the keys of an SVCB record do not strictly increase'],
    'SVCB with key 0 twice' => [64, "\x00\x01\x00\x00\x00\x00\x02\x00\x03\x00\x00\x00\x02\x00\x03\x00\x03\x00\x02\x00\x35", 'the keys of an SVCB record do not strictly increase'],
    'HTTPS with keys out of order' => [65, "\x00\x01\x00\x00\x04\x00\x04\xc0\x00\x02\x01\x00\x03\x00\x02\x00\x35", 'the keys of an HTTPS record do not strictly increase'],
    'SVCB with an empty mandatory list (RFC 9460, D.3, figure 12)' => [64, "\x00\x01\x00\x00\x00\x00\x00", 'the mandatory keys of an SVCB record'],
    'SVCB with half a mandatory key' => [64, "\x00\x01\x00\x00\x00\x00\x03\x00\x03\x00\x00\x03\x00\x02\x00\x35", 'the mandatory keys of an SVCB record'],
    'SVCB with a mandatory key it does not have (RFC 9460, D.3, figure 14)' => [64, "\x00\x01\x00\x00\x00\x00\x02\x00\x7b", 'the mandatory keys of an SVCB record'],
    'SVCB with mandatory in its own list (RFC 9460, D.3, figure 15)' => [64, "\x00\x01\x00\x00\x00\x00\x02\x00\x00", 'the mandatory keys of an SVCB record'],
    'SVCB with a mandatory key twice (RFC 9460, D.3, figure 16)' => [64, "\x00\x01\x00\x00\x00\x00\x04\x00\x7b\x00\x7b\x00\x7b\x00\x03abc", 'the mandatory keys of an SVCB record'],
    'SVCB with mandatory keys out of order' => [64, "\x00\x01\x00\x00\x00\x00\x04\x00\x04\x00\x03\x00\x03\x00\x02\x00\x35\x00\x04\x00\x04\xc0\x00\x02\x01", 'the mandatory keys of an SVCB record'],
    'SVCB with an empty alpn (RFC 9460, D.3, figure 12)' => [64, "\x00\x01\x00\x00\x01\x00\x00", 'the alpn of an SVCB record names no protocol'],
    'SVCB with an alpn that has an empty protocol' => [64, "\x00\x01\x00\x00\x01\x00\x04\x02h2\x00", 'a protocol in the alpn of an SVCB record is empty or runs past it'],
    'SVCB with an alpn whose protocol runs past it' => [64, "\x00\x01\x00\x00\x01\x00\x03\x03h2", 'a protocol in the alpn of an SVCB record is empty or runs past it'],
    'SVCB with a value for no-default-alpn (RFC 9460, D.3, figure 13)' => [64, "\x00\x01\x00\x00\x01\x00\x03\x02h2\x00\x02\x00\x03abc", 'no-default-alpn'],
    'SVCB with no-default-alpn and no alpn' => [64, "\x00\x01\x00\x00\x02\x00\x00", 'no-default-alpn'],
    'SVCB with an empty port (RFC 9460, D.3, figure 12)' => [64, "\x00\x01\x00\x00\x03\x00\x00", 'the port of an SVCB record is not 2 bytes long'],
    'SVCB with a port of one byte' => [64, "\x00\x01\x00\x00\x03\x00\x01\x35", 'the port of an SVCB record is not 2 bytes long'],
    'SVCB with a port of three bytes' => [64, "\x00\x01\x00\x00\x03\x00\x03\x00\x00\x35", 'the port of an SVCB record is not 2 bytes long'],
    'SVCB with no IPv4 hints (RFC 9460, D.3, figure 12)' => [64, "\x00\x01\x00\x00\x04\x00\x00", 'the IPv4 hints of an SVCB record'],
    'SVCB with an IPv4 hint of five bytes' => [64, "\x00\x01\x00\x00\x04\x00\x05\xc0\x00\x02\x01\x00", 'the IPv4 hints of an SVCB record'],
    'SVCB with no IPv6 hints (RFC 9460, D.3, figure 12)' => [64, "\x00\x01\x00\x00\x06\x00\x00", 'the IPv6 hints of an SVCB record'],
    'HTTPS with an IPv6 hint of seventeen bytes' => [65, "\x00\x01\x00\x00\x06\x00\x11" . str_repeat("\x00", 17), 'the IPv6 hints of an HTTPS record'],
    'TLSA cut inside its three numbers' => [52, "\x00\x00", 'a TLSA record is shorter than its three numbers'],
    'TLSA with no data' => [52, '', 'a TLSA record is shorter than its three numbers'],
    'SSHFP cut inside its two numbers' => [44, "\x02", 'an SSHFP record is shorter than its two numbers'],
    'SSHFP with no data' => [44, '', 'an SSHFP record is shorter than its two numbers'],
    'MX whose exchange points into its own preference' => [15, "\x00\x0a\xc0\x00", 'a name is compressed in data that stands alone'],
    'SOA whose mailbox points at its primary' => [6, "\x03ns1\x00\x04host\xc0\x00" . str_repeat("\x00", 20), 'a name is compressed in data that stands alone'],
    'SRV whose target points into its numbers' => [33, "\x00\x00\x00\x00\x00\x00\xc0\x05", 'a name is compressed in data that stands alone'],
    'NAPTR whose replacement points into its strings' => [35, pack('n2', 1, 2) . "\x00\x00\x00\xc0\x06", 'a name is compressed in data that stands alone'],
    'SVCB whose target points into its priority' => [64, "\x00\x00\xc0\x00", 'a name is compressed in data that stands alone'],
]);

it('refuses a name inside a message that runs past the record', function (int $type, string $rdata, int $length, string $what): void {
    $message = "\x07example\x03com\x00" . $rdata;

    expect(static fn(): RecordInterface => Records::at('example.com', $type, 300, $message, 13, $length))->toThrow(Malformed::class, $what);
})->with([
    'CNAME whose name ends in the next record' => [5, "\x03www\x03com\x00", 6, 'the data of a CNAME record is not one name'],
    'MX whose name starts in the next record' => [15, "\x00\x0a\x04mail\x00", 2, 'the data of an MX record is not a preference and one name'],
    'SOA whose numbers are in the next record' => [6, "\x00\x00" . str_repeat("\x00", 20), 12, 'the data of an SOA record is not two names and five numbers'],
    'SVCB whose parameter ends in the next record' => [64, "\x00\x01\x00\x00\x03\x00\x02\x00\x35", 8, 'a parameter of an SVCB record runs past its data'],
    'TXT whose string ends in the next record' => [16, "\x05hello", 5, 'a string of a TXT record runs past its data'],
    'NAPTR whose string ends in the next record' => [35, pack('n2', 1, 2) . "\x01U\x00\x00\x00", 5, 'a string of a NAPTR record runs past its data'],
    'NAPTR whose replacement ends in the next record' => [35, pack('n2', 1, 2) . "\x00\x00\x00\x03com\x00", 9, 'the data of a NAPTR record is not two numbers, three strings and one name'],
    'CAA whose tag ends in the next record' => [257, "\x00\x05issue", 6, 'the data of a CAA record is not flags, a tag and a value'],
    'SVCB whose target ends in the next record' => [64, "\x00\x01\x03foo\x00", 4, 'the target of an SVCB record runs past its data'],
    'HTTPS whose target ends in the next record' => [65, "\x00\x01\x03foo\x00", 2, 'the target of an HTTPS record runs past its data'],
    'SRV whose name starts in the next record' => [33, pack('n3', 1, 2, 3) . "\x00", 2, 'the data of an SRV record is not three numbers and one name'],
    'NS whose name ends in the next record' => [2, "\x03ns1\x00", 4, 'the data of an NS record is not one name'],
]);

it('reads in alias form the parameters whose meaning it checks in service form (RFC 9460, 2.4.2)', function (int $type, string $params, string $what, array $own) use ($svcb, $foo): void {
    expect(static fn(): RecordInterface => Records::from('example.com', $type, 300, "\x00\x01" . $foo . $params))->toThrow(Malformed::class, $what)
        ->and(get_object_vars(Records::from('example.com', $type, 300, "\x00\x00" . $foo . $params)))->toBe(['name' => 'example.com', 'type' => $type, 'ttl' => 300, 'data' => "\x00\x00" . $foo . $params, 'priority' => 0, 'target' => 'foo.example.com', ...$svcb, ...$own]);
})->with([
    'a mandatory key it does not have' => [64, "\x00\x00\x00\x02\x00\x7b", 'the mandatory keys of an SVCB record', ['params' => [0 => "\x00\x7b"]]],
    'mandatory in its own list' => [64, "\x00\x00\x00\x02\x00\x00", 'the mandatory keys of an SVCB record', ['params' => [0 => "\x00\x00"]]],
    'a mandatory key twice' => [64, "\x00\x00\x00\x04\x00\x7b\x00\x7b\x00\x7b\x00\x03abc", 'the mandatory keys of an SVCB record', ['params' => [0 => "\x00\x7b\x00\x7b", 123 => 'abc']]],
    'mandatory keys out of order' => [65, "\x00\x00\x00\x04\x00\x04\x00\x03\x00\x03\x00\x02\x00\x35\x00\x04\x00\x04\xc0\x00\x02\x01", 'the mandatory keys of an HTTPS record', ['port' => 53, 'ipv4Hints' => ['192.0.2.1'], 'params' => [0 => "\x00\x04\x00\x03", 3 => "\x00\x35", 4 => "\xc0\x00\x02\x01"]]],
    'no-default-alpn and no alpn' => [64, "\x00\x02\x00\x00", 'no-default-alpn of an SVCB record has no alpn', ['defaultAlpn' => false, 'params' => [2 => '']]],
]);

it('keeps the checks of the wire format in alias form', function (int $type, string $params, string $what) use ($foo): void {
    expect(static fn(): RecordInterface => Records::from('example.com', $type, 300, "\x00\x00" . $foo . $params))->toThrow(Malformed::class, $what);
})->with([
    'keys out of order' => [64, "\x00\x03\x00\x02\x00\x35\x00\x01\x00\x03\x02h2", 'the keys of an SVCB record do not strictly increase'],
    'a key twice' => [65, "\x00\x7b\x00\x03abc\x00\x7b\x00\x03def", 'the keys of an HTTPS record do not strictly increase'],
    'a parameter that runs past its data' => [64, "\x00\x03\x00\x02\x00", 'a parameter of an SVCB record runs past its data'],
    'an empty mandatory list' => [64, "\x00\x00\x00\x00", 'the mandatory keys of an SVCB record are not whole keys'],
    'half a mandatory key' => [64, "\x00\x00\x00\x03\x00\x03\x00\x00\x03\x00\x02\x00\x35", 'the mandatory keys of an SVCB record are not whole keys'],
    'a value for no-default-alpn' => [64, "\x00\x01\x00\x03\x02h2\x00\x02\x00\x03abc", 'the no-default-alpn of an SVCB record has a value'],
    'an empty alpn' => [64, "\x00\x01\x00\x00", 'the alpn of an SVCB record names no protocol'],
    'a port of one byte' => [64, "\x00\x03\x00\x01\x35", 'the port of an SVCB record is not 2 bytes long'],
    'an IPv4 hint of five bytes' => [64, "\x00\x04\x00\x05\xc0\x00\x02\x01\x00", 'the IPv4 hints of an SVCB record'],
    'an IPv6 hint of seventeen bytes' => [65, "\x00\x06\x00\x11" . str_repeat("\x00", 17), 'the IPv6 hints of an HTTPS record'],
]);

it('reads the remaining seconds into a record of the same data, as the cache does', function (): void {
    $record = Records::from('example.com', 15, 300, "\x00\x0a\x04mail\x07example\x03com\x00");
    $later = Records::from($record->name, $record->type, 120, $record->data);

    expect($later)->toBeInstanceOf(Mx::class)
        ->and(get_object_vars($later))->toBe([...get_object_vars($record), 'ttl' => 120]);
});
