<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\ClientHello;
use PsrComponents\Async\Tests\Support\Hellos;
use PsrComponents\Dns\Internal\Encoder as DnsEncoder;
use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\FrameType;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
use PsrComponents\Http\Client\Internal\Quic\Php\FrameCodec;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames as Quic;
use PsrComponents\Http\Client\Internal\Quic\Php\Keys;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeType;
use PsrComponents\Http\Client\Internal\Tls13\KeyShare;
use PsrComponents\Http\Client\Internal\Tls13\Messages;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\RfcVectors;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tests\Tls13\Rfc8448;
use PsrComponents\Tools\Fuzz\Tls13Client;

require __DIR__ . '/../../vendor/autoload.php';

/**
 * @param list<string> $messages
 *
 * @return array<string, string>
 */
function flightSeeds(string $prefix, array $messages): array
{
    $seeds = [];

    foreach ($messages as $index => $message) {
        $seeds[sprintf('%s-%d-%02x', $prefix, $index, ord($message[0]))] = \chr(match (true) {
            $index === 0 => 0,
            $index < 5 => 1,
            default => 2,
        }) . $message;
    }

    $seeds[$prefix . '-flight'] = "\x78" . implode('', $messages);

    return $seeds;
}

/** @return list<string> */
function flightMessages(string $flight): array
{
    return array_map(static fn(array $message): string => Tls13Server::message($message[0], $message[1]), Messages::split($flight));
}

/** @return array<string, string> */
function tls13Seeds(): array
{
    $rfc8448 = array_map(static fn(string $hex): string => (string) hex2bin($hex), [
        Rfc8448::SERVER_HELLO,
        Rfc8448::ENCRYPTED_EXTENSIONS,
        Rfc8448::CERTIFICATE,
        Rfc8448::CERTIFICATE_VERIFY,
    ]);
    $rfc8448[] = Tls13Server::message(HandshakeType::Finished, (string) hex2bin(Rfc8448::SERVER_VERIFY_DATA));
    $secp256r1 = KeyShare::generate(NamedGroup::Secp256r1);
    $server = new Tls13Server();
    $hello = $server->serverHello(Tls13Client::create($secp256r1)->start());
    $retry = new Tls13Server();
    $clientHello = Tls13Client::create($secp256r1)->start();

    return [
        ...flightSeeds('rfc8448', $rfc8448),
        ...flightSeeds('ours', [$hello, ...flightMessages($server->flight()), Tls13Server::ticket()]),
        'ours-retry-secp256r1' => "\x00" . $retry->helloRetryRequest($clientHello, NamedGroup::Secp256r1) . $retry->serverHello($clientHello, NamedGroup::Secp256r1),
        'ours-retry-oversized-cookie' => "\x00" . new Tls13Server()->helloRetryRequest($clientHello, null, str_repeat('c', 65_400)),
    ];
}

/** @return array<string, string> */
function x509Seeds(): array
{
    $cases = Certificates::validation();
    $seeds = [
        'intermediate' => $cases['leaf from an intermediate']['chain'][1],
        'intermediate-name-constrained' => $cases['name-constrained leaf']['chain'][1],
    ];

    foreach (['1024-bit RSA leaf', 'common name only', 'indefinite-length subjectAltName', 'IP host against a DNS name', 'IPv4 host', 'leaf from an intermediate', 'leaf from the root', 'name-constrained leaf', 'subjectAltName in a constructed OCTET STRING under a name-constrained CA', 'subjectAltName longer than its extension', 'subjectAltName with a truncated length', 'subjectAltName with trailing bytes', 'trailing-dot name', 'wildcard leftmost'] as $name) {
        $seeds['leaf-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-')] = $cases[$name]['chain'][0];
    }

    foreach ([
        'san-comma-in-name' => '300c820a612c20444e533a622e63',
        'san-constructed-name' => '3021820f616c6c6f7765642e6578616d706c65a20e040c62616e6b2e6578616d706c65',
        'san-dns-and-email' => '3013820f616c6c6f7765642e6578616d706c658100',
        'san-high-tag' => '30049f1f0161',
        'san-ip-wrong-length' => '3006870201028200',
        'san-long-form' => '308180' . str_repeat('820f616c6c6f7765642e6578616d706c65', 7) . '820d6162636465666768696a6b6c6d',
        'san-nul-in-name' => '30058203610062',
        'san-unknown-tag' => '30028900',
    ] as $name => $value) {
        $seeds[$name] = Certificates::withSubjectAltName((string) hex2bin($value));
    }

    $seeds['san-set-for-sequence'] = Certificates::withExtensionValue($seeds['san-dns-and-email'], null, Certificates::wrap(0x04, Certificates::wrap(0x31, Certificates::dnsName('allowed.example'))));

    return $seeds;
}

/** @return array<string, string> */
function quicPacketSeeds(): array
{
    $keys = Keys::derive(CipherSuite::Aes128GcmSha256, '12345678901234567890123456789012');
    $initial = RfcVectors::bytes(RfcVectors::SERVER_INITIAL_PACKET);
    $handshake = Packets::seal(PacketType::Handshake, '', 'srv', '', 0, -1, "\x01", $keys);
    $short = Packets::seal(PacketType::OneRtt, 'abcd', '', '', 3, -1, "\x01", $keys);

    return [
        'coalesced' => "\x04" . $initial . $handshake . $short,
        'short' => "\x04" . $short,
    ];
}

/** @return array<string, string> */
function quicFrameSeeds(): array
{
    return array_map(static fn(string $hex): string => (string) hex2bin($hex), [
        'ack-ranges' => '01020a0501020102',
        'close' => '021c0a060178',
        'crypto' => '0006000568656c6c6f',
        'stream' => '020f04412c0161',
    ]);
}

/** @return array<string, string> */
function quicParameterSeeds(): array
{
    $typical = new TransportParameters(
        originalDestinationConnectionId: (string) hex2bin('8394c8f03e515708'),
        maxIdleTimeout: 30_000,
        statelessResetToken: str_repeat("\x5a", 16),
        initialMaxData: 1_048_576,
        initialMaxStreamDataBidiLocal: 262_144,
        initialMaxStreamDataBidiRemote: 262_144,
        initialMaxStreamDataUni: 262_144,
        initialMaxStreamsBidi: 100,
        initialMaxStreamsUni: 3,
        activeConnectionIdLimit: 4,
        initialSourceConnectionId: 'srv',
    );
    $everything = new TransportParameters(
        originalDestinationConnectionId: (string) hex2bin('8394c8f03e515708'),
        maxIdleTimeout: 60_000,
        statelessResetToken: str_repeat("\xa5", 16),
        maxUdpPayloadSize: 1_472,
        initialMaxData: 16_777_216,
        initialMaxStreamDataBidiLocal: 1_048_576,
        initialMaxStreamDataBidiRemote: 1_048_576,
        initialMaxStreamDataUni: 1_048_576,
        initialMaxStreamsBidi: 128,
        initialMaxStreamsUni: 16,
        ackDelayExponent: 5,
        maxAckDelay: 100,
        disableActiveMigration: true,
        preferredAddress: str_repeat("\x07", 41),
        activeConnectionIdLimit: 8,
        initialSourceConnectionId: 'srv',
        retrySourceConnectionId: 'retry',
    );

    return [
        'all-fields' => $everything->encode(),
        'duplicate' => (string) hex2bin('010101010102'),
        'empty' => '',
        'migration-with-value' => (string) hex2bin('0c0101'),
        'server-typical' => $typical->encode(),
        'short-token' => (string) hex2bin('020400000000'),
        'unknown-parameter' => (string) hex2bin('5a2b02aabb040105'),
    ];
}

/** @return array<string, string> */
function quicConnectionSeeds(): array
{
    $op = static fn(int $selector, string $payload): string => \chr($selector) . VarInt::encode(\strlen($payload)) . $payload;
    $frames = static fn(object ...$sent): string => implode('', array_map(FrameCodec::encode(...), $sent));
    $sealed = static fn(object ...$sent): string => $op(0, $frames(...$sent));
    $initial = static fn(object ...$sent): string => $op(1, $frames(...$sent));
    $wait = static fn(int $milliseconds): string => $op(3, $milliseconds < 256 ? \chr($milliseconds) : pack('n', $milliseconds));
    $open = $op(4, "\x00");
    $write = static fn(int $id, string $bytes, bool $fin): string => $op(4, \chr($fin ? 0x81 : 0x01) . \chr($id) . $bytes);
    $read = static fn(int $id): string => $op(4, "\x02" . \chr($id));

    return [
        'close' => "\x01" . $open . $write(0, 'x', false) . $sealed(new Quic\ConnectionClose(false, 0x0a, 0x08, 'going away')) . $write(0, 'after', false) . $read(0) . $open . $sealed(new Quic\Ping()) . $wait(100) . $wait(5_000),
        'every-frame' => "\x01" . $open . $write(0, 'request', false)
            . $sealed(new Quic\Padding()) . $sealed(new Quic\Ping()) . $sealed(new Quic\Ack(0, 0, [[0, 0]], [0, 0, 0]))
            . $sealed(new Quic\ResetStream(3, 0x10c, 0)) . $sealed(new Quic\StopSending(0, 0x10c)) . $sealed(new Quic\NewToken('a token for the next connection'))
            . $sealed(new Quic\Stream(7, 0, 'pushed', true)) . $sealed(new Quic\MaxData(1 << 21)) . $sealed(new Quic\MaxStreamData(0, 1 << 19))
            . $sealed(new Quic\MaxStreams(200, true)) . $sealed(new Quic\MaxStreams(10, false)) . $sealed(new Quic\DataBlocked(1_000))
            . $sealed(new Quic\StreamDataBlocked(0, 1_000)) . $sealed(new Quic\StreamsBlocked(3, true)) . $sealed(new Quic\StreamsBlocked(3, false))
            . $sealed(new Quic\NewConnectionId(1, 0, 'server02', str_repeat("\xa1", 16))) . $sealed(new Quic\PathChallenge('12345678')) . $sealed(new Quic\HandshakeDone())
            . $sealed(new Quic\PathResponse('12345678')) . $sealed(new Quic\Crypto(0, "\x04\x00\x00\x00")) . $sealed(new Quic\RetireConnectionId(0)),
        'handshake' => "\x00" . $wait(1) . $initial(new Quic\Ack(0, 0, [[0, 0]]), new Quic\Ping()) . $initial(new Quic\Crypto(0, "\x02\x00\x00\x20" . str_repeat("\x00", 8)))
            . $op(2, "\xc0\x00\x00\x00\x01\x08client01\x08server01\x00\x01\x00") . $wait(200) . $wait(30_000),
        'handshake-answered' => "\x02" . $initial(new Quic\Ping()) . $initial(new Quic\Crypto(5_000, 'late')) . $op(2, str_repeat("\x40", 40)) . $wait(250) . $wait(10_000),
        'idle' => "\x01" . $wait(255) . $wait(15_000) . $sealed(new Quic\Ping()) . $wait(15_000) . $wait(31_000),
        'new-connection-ids' => "\x01" . $sealed(...array_map(static fn(int $sequence): object => new Quic\NewConnectionId($sequence, 0, pack('J', $sequence), str_repeat(\chr($sequence), 16)), range(1, 200))),
        'overlapping-fragments' => "\x01"
            . $sealed(new Quic\Stream(3, 0, 'abcdef', false), new Quic\Stream(3, 3, 'defghi', false), new Quic\Stream(3, 1, 'bcd', false), new Quic\Stream(3, 20, 'uvw', false), new Quic\Stream(3, 18, 'stuv', false))
            . $read(3) . $sealed(new Quic\Stream(3, 4, 'XXXX', false)) . $read(3)
            . $sealed(new Quic\Crypto(0, 'abcdef'), new Quic\Crypto(3, 'defghi'), new Quic\Crypto(1, 'bcd')),
        'reset-then-data' => "\x01" . $open . $write(0, 'request', true) . $sealed(new Quic\Stream(0, 0, 'he', false)) . $sealed(new Quic\ResetStream(0, 0x10c, 5))
            . $sealed(new Quic\Stream(0, 2, 'llo', false)) . $read(0) . $sealed(new Quic\Stream(0, 2, 'llo!', false)),
        'stream-echo' => "\x01" . $open . $write(0, 'hello', true) . $sealed(new Quic\Ack(0, 0, [[0, 0]]), new Quic\Stream(0, 0, 'hello', true)) . $read(0) . $wait(25),
    ];
}

/** @return array<string, string> */
function qpackSeeds(): array
{
    $encoder = new Encoder();

    $sections = static fn(string ...$sections): string => pack('C', \count($sections)) . implode('', array_map(static fn(string $section): string => pack('n', \strlen($section)) . $section, $sections));

    return [
        'encoder-instruction' => $sections() . "\x20",
        'request' => $sections($encoder->encode([[':method', 'GET'], [':scheme', 'https'], [':authority', 'example.com'], [':path', '/index.html'], ['user-agent', 'psr-components'], ['accept', '*/*'], ['x-custom', 'value']])),
        'response' => $sections($encoder->encode([[':status', '200'], ['content-type', 'text/html; charset=utf-8'], ['content-length', '1234'], ['cache-control', 'max-age=60'], ['x-request-id', 'abc123']])),
        'rfc9204-b1' => $sections((string) hex2bin('0000510b2f696e6465782e68746d6c')),
        'sections-with-0xff' => $sections($encoder->encode([['x-bytes', "\xff\xfe\xff"]]), $encoder->encode([['accept', '*/*']])) . "\x41",
    ];
}

/** @return array<string, string> */
function h3FrameSeeds(): array
{
    $encoder = new Encoder();
    $headers = Frames::encode(FrameType::HEADERS, $encoder->encode([[':status', '200'], ['content-type', 'text/plain']]));

    return [
        'goaway' => "\x01" . Frames::encode(FrameType::GOAWAY, "\x08"),
        'request-sequence' => "\x00" . $headers . Frames::encode(FrameType::DATA, 'hello') . Frames::encode(0x21, 'grease') . Frames::encode(FrameType::HEADERS, $encoder->encode([['etag', '"x"']])),
        'settings' => "\x01" . Frames::settings([0x06 => 65_536, 0x01 => 0, 0x07 => 0]),
    ];
}

/** @return array<string, string> */
function altSvcSeeds(): array
{
    return [
        'h3' => 'h3=":443"',
        'h3-and-draft' => 'h3=":443"; ma=3600, h3-29=":443"; ma=3600',
        'host-kept' => 'h2="new.example.org:80"',
        'ipv6-host' => 'h3="[::1]:8443"',
        'percent-protocol' => 'w%3D%3D=":443"',
        'whitespace-quoted-ma' => 'h3 = ":443" ; ma = "60" ; persist=1',
        'huge-ma' => 'h3=":443"; ma=99999999999999999999',
        'quoted-pair' => 'h3="\\:443"',
        'clear' => 'clear',
        'clear-with-alternative' => 'clear, h3=":443"',
        'unquoted-authority' => 'h3=:443',
        'port-zero' => 'h3=":0"',
        'negative-ma' => 'h3=":443"; ma=-1',
        'unterminated-quote' => 'h3=":443',
        'bad-percent' => 'h%zz=":443"',
        'seventeen-alternatives' => 'h3=":1", h3=":2", h3=":3", h3=":4", h3=":5", h3=":6", h3=":7", h3=":8", h3=":9", h3=":10", h3=":11", h3=":12", h3=":13", h3=":14", h3=":15", h3=":16", h3=":17"',
    ];
}

/** @return array<string, string> */
function clientHelloSeeds(): array
{
    $padded = Hellos::record('b.test', ['h2'], padding: ClientHello::LONGEST - 4 - \strlen(Hellos::record('b.test', ['h2'])));
    $split = Hellos::record('b.test', ['h2', 'http/1.1'], padding: 17_000);

    return [
        'name-and-protocols' => Hellos::record('b.test', ['h2', 'http/1.1']),
        'neither' => Hellos::record(null),
        'name-only' => Hellos::record('b.test'),
        'protocols-only' => Hellos::record(null, ['h2', 'http/1.1']),
        'longest-name' => Hellos::record(str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 61)),
        'padded-to-one-record' => $padded,
        'split-over-two-records' => $split,
        'application-data' => "\x17\x03\x03\x00\x05hello",
        'three-bytes' => "\x16\x03\x01",
    ];
}

/** @return array<string, string> */
function dnsMessageSeeds(): array
{
    $record = static fn(int $type, string $data, string $name = "\xc0\x0c", int $ttl = 300, int $class = 1): string => $name . pack('nnNn', $type, $class, $ttl, \strlen($data)) . $data;
    $reply = static fn(int $type, array $answers = [], array $authority = [], array $additional = [], int $flags = 0x8180): string => "\x12\x34" . pack('n5', $flags, 1, \count($answers), \count($authority), \count($additional)) . "\x07example\x03com\x00" . pack('n2', $type, 1) . implode('', [...$answers, ...$authority, ...$additional]);
    $soa = $record(6, "\x03ns1\xc0\x0c\x0ahostmaster\xc0\x0c" . pack('N5', 2026122901, 7200, 3600, 1209600, 300));

    return [
        'addresses-61-bytes' => $reply(1, [$record(1, "\xc0\x00\x02\x01"), $record(1, "\xc0\x00\x02\x02")]),
        'txt-1089-bytes' => $reply(16, array_fill(0, 20, $record(16, "\x28" . str_repeat('abcdefghij', 4)))),
        'aaaa' => $reply(28, [$record(28, "\x20\x01\x0d\xb8" . str_repeat("\x00", 11) . "\x01")]),
        'ns' => $reply(2, [$record(2, "\x03ns1\xc0\x0c"), $record(2, "\x03ns2\xc0\x0c")]),
        'cname' => $reply(5, [$record(5, "\x03www\xc0\x0c")]),
        'dname' => $reply(39, [$record(39, "\x07example\x03net\x00")]),
        'ptr' => $reply(12, [$record(12, "\x04host\xc0\x0c")]),
        'mx' => $reply(15, [$record(15, "\x00\x0a\x04mail\xc0\x0c"), $record(15, "\x00\x14\x00")]),
        'soa' => $reply(6, [$soa]),
        'srv' => $reply(33, [$record(33, pack('n3', 10, 60, 5060) . "\x03sip\xc0\x0c")]),
        'naptr' => $reply(35, [$record(35, pack('n2', 100, 10) . "\x01S\x07SIP+D2U\x00\x04_sip\x04_udp\xc0\x0c")]),
        'caa' => $reply(257, [$record(257, "\x80\x05issueca1.example.net"), $record(257, "\x00\x09issuewild;")]),
        'svcb' => $reply(64, [$record(64, "\x00\x10\x03foo\x07example\x03org\x00\x00\x00\x00\x04\x00\x01\x00\x04\x00\x01\x00\x09\x02h2\x05h3-19\x00\x04\x00\x04\xc0\x00\x02\x01")]),
        'https' => $reply(65, [$record(65, "\x00\x00\x03foo\xc0\x0c"), $record(65, "\x00\x01\x00\x00\x01\x00\x06\x02h3\x02h2\x00\x02\x00\x00\x00\x03\x00\x02\x01\xbb\x00\x05\x00\x04\xfe\x0d\x00\x00\x00\x06\x00\x10\x20\x01\x0d\xb8" . str_repeat("\x00", 11) . "\x01")]),
        'tlsa' => $reply(52, [$record(52, "\x00\x00\x01" . hash('sha256', 'example.com', true))]),
        'sshfp' => $reply(44, [$record(44, "\x02\x01" . hash('sha1', 'example.com', true))]),
        'raw' => $reply(99, [$record(99, "\x0bv=spf1 -all"), $record(1, "\x07", "\xc0\x0c", 300, 3)]),
        'opt' => $reply(1, [$record(1, "\xc0\x00\x02\x01")], [], [$record(41, "\x00\x0a\x00\x08" . str_repeat("\xab", 8), "\x00", 0x01008000, 1_232)], 0x8180),
        'truncated' => $reply(16, [$record(16, "\x28" . str_repeat('abcdefghij', 4))], [], [$record(41, '', "\x00", 0, 1_232)], 0x8380),
        'no-such-name' => $reply(1, [], [$soa], [], 0x8183),
        'three-pointers-deep' => $reply(5, [$record(5, "\x01a\xc0\x0c"), $record(5, "\x01b\xc0\x29", "\xc0\x29"), $record(1, "\xc0\x00\x02\x01", "\x01c\xc0\x39")]),
        'query' => DnsEncoder::query(0x1234, 'example.com', 1),
        'query-without-edns' => DnsEncoder::query(0x1234, 'example.com', 28, false),
    ];
}

$targets = ['tls13', 'x509', 'quic-packets', 'quic-frames', 'quic-parameters', 'quic-connection', 'qpack', 'h3-frames', 'alt-svc', 'client-hello', 'dns-message'];
$target = $argv[1] ?? '';
$directory = $argv[2] ?? __DIR__ . '/corpus/' . $target;

if (!in_array($target, $targets, true) || !is_dir($directory)) {
    fwrite(STDERR, 'Usage: php tools/fuzz/seeds.php <' . implode('|', $targets) . '> [directory]' . PHP_EOL);
    exit(2);
}

$corpus = (string) realpath(__DIR__ . '/corpus');
$resolved = (string) realpath($directory);

if (!str_starts_with($resolved . '/', $corpus . '/') && array_diff(scandir($resolved) ?: [], ['.', '..']) !== []) {
    fwrite(STDERR, sprintf('Refusing to write seeds into %s: it is outside tools/fuzz/corpus and not empty. Pass an empty directory or one under tools/fuzz/corpus.', $directory) . PHP_EOL);
    exit(2);
}

$seeds = match ($target) {
    'tls13' => tls13Seeds(),
    'x509' => x509Seeds(),
    'quic-packets' => quicPacketSeeds(),
    'quic-frames' => quicFrameSeeds(),
    'quic-parameters' => quicParameterSeeds(),
    'quic-connection' => quicConnectionSeeds(),
    'qpack' => qpackSeeds(),
    'h3-frames' => h3FrameSeeds(),
    'alt-svc' => altSvcSeeds(),
    'client-hello' => clientHelloSeeds(),
    'dns-message' => dnsMessageSeeds(),
};

foreach ($seeds as $name => $bytes) {
    file_put_contents($directory . '/' . $name, $bytes);
}

echo sprintf('Wrote %d %s seeds to %s.', count($seeds), $target, $directory), PHP_EOL;
