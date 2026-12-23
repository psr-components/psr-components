<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Fields\Primitives;
use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Hpack\DynamicTable;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
use PsrComponents\Http\Client\Internal\Redaction;
use Random\Engine\Mt19937;
use Random\Randomizer;

function hpackSeries(int $tableSize, array $blocks): void
{
    $hpack = new Hpack(decoderTableSize: $tableSize);

    foreach ($blocks as [$hex, $fields]) {
        expect($hpack->decode((string) hex2bin($hex)))->toBe($fields);
    }
}

function hpackFailure(string $block, int $tableSize = 4096): ?ProtocolError
{
    try {
        new Hpack(decoderTableSize: $tableSize)->decode($block);
    } catch (ProtocolError $error) {
        return $error;
    }

    return null;
}

$requests = [
    [[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'www.example.com']],
    [[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'www.example.com'], ['cache-control', 'no-cache']],
    [[':method', 'GET'], [':scheme', 'https'], [':path', '/index.html'], [':authority', 'www.example.com'], ['custom-key', 'custom-value']],
];
$responses = [
    [[':status', '302'], ['cache-control', 'private'], ['date', 'Mon, 21 Oct 2013 20:13:21 GMT'], ['location', 'https://www.example.com']],
    [[':status', '307'], ['cache-control', 'private'], ['date', 'Mon, 21 Oct 2013 20:13:21 GMT'], ['location', 'https://www.example.com']],
    [[':status', '200'], ['cache-control', 'private'], ['date', 'Mon, 21 Oct 2013 20:13:22 GMT'], ['location', 'https://www.example.com'], ['content-encoding', 'gzip'], ['set-cookie', 'foo=ASDJKHQKBZXOQWEOPIUAXQWEOIU; max-age=3600; version=1']],
];

it('decodes the requests of RFC 7541 C.3 and C.4', function () use ($requests): void {
    hpackSeries(4096, [['828684410f7777772e6578616d706c652e636f6d', $requests[0]], ['828684be58086e6f2d6361636865', $requests[1]], ['828785bf400a637573746f6d2d6b65790c637573746f6d2d76616c7565', $requests[2]]]);
    hpackSeries(4096, [['828684418cf1e3c2e5f23a6ba0ab90f4ff', $requests[0]], ['828684be5886a8eb10649cbf', $requests[1]], ['828785bf408825a849e95ba97d7f8925a849e95bb8e8b4bf', $requests[2]]]);
});

it('decodes the responses of RFC 7541 C.5 and C.6 with evictions', function () use ($responses): void {
    hpackSeries(256, [['4803333032580770726976617465611d4d6f6e2c203231204f637420323031332032303a31333a323120474d546e1768747470733a2f2f7777772e6578616d706c652e636f6d', $responses[0]], ['4803333037c1c0bf', $responses[1]], ['88c1611d4d6f6e2c203231204f637420323031332032303a31333a323220474d54c05a04677a69707738666f6f3d4153444a4b48514b425a584f5157454f50495541585157454f49553b206d61782d6167653d333630303b2076657273696f6e3d31', $responses[2]]]);
    hpackSeries(256, [['488264025885aec3771a4b6196d07abe941054d444a8200595040b8166e082a62d1bff6e919d29ad171863c78f0b97c8e9ae82ae43d3', $responses[0]], ['4883640effc1c0bf', $responses[1]], ['88c16196d07abe941054d444a8200595040b8166e084a62d1bffc05a839bd9ab77ad94e7821dd7f2e6c7b335dfdfcd5b3960d5af27087f3672c1ab270fb5291f9587316065c003ed4ee5b1063d5007', $responses[2]]]);
});

it('evicts the oldest entries of a dynamic table first', function (): void {
    $table = new DynamicTable(256);
    $table->add(':status', '302');
    $table->add('cache-control', 'private');
    $table->add('date', 'Mon, 21 Oct 2013 20:13:21 GMT');
    $table->add('location', 'https://www.example.com');
    $table->add(':status', '307');

    expect($table->entries())->toBe([[':status', '307'], ['location', 'https://www.example.com'], ['date', 'Mon, 21 Oct 2013 20:13:21 GMT'], ['cache-control', 'private']])
        ->and($table->size())->toBe(222)
        ->and($table->get(1))->toBe([':status', '307'])
        ->and($table->get(5))->toBeNull()
        ->and($table->find('location', 'https://www.example.com'))->toBe([2, true])
        ->and($table->find('date', 'other'))->toBe([3, false])
        ->and($table->find('x', 'y'))->toBe([0, false]);

    $table->add('huge', str_repeat('x', 300));

    expect($table->entries())->toBe([])->and($table->size())->toBe(0);

    $table->add('a', 'b');
    $table->resize(10);

    expect($table->entries())->toBe([]);
});

it('finds the newest entry of a dynamic table that matches', function (): void {
    $table = new DynamicTable(4096);
    $table->add('etag', '"a"');
    $table->add('date', 'one');
    $table->add('etag', '"b"');
    $table->add('etag', '"a"');

    expect($table->find('etag', '"a"'))->toBe([1, true])
        ->and($table->find('etag', '"b"'))->toBe([2, true])
        ->and($table->find('etag', '"c"'))->toBe([1, false])
        ->and($table->find('date', 'one'))->toBe([3, true])
        ->and($table->find('date', 'two'))->toBe([3, false]);
});

it('forgets the entries a dynamic table evicts and keeps the ones added again', function (): void {
    $table = new DynamicTable(3 * 34);
    $table->add('a', '1');
    $table->add('b', '1');

    expect($table->find('a', '1'))->toBe([2, true]);

    $table->add('a', '1');
    $table->add('c', '1');

    expect($table->find('a', '1'))->toBe([2, true])
        ->and($table->find('a', '2'))->toBe([2, false])
        ->and($table->count())->toBe(3);

    $table->add('d', '1');

    expect($table->find('b', '1'))->toBe([0, false])
        ->and($table->find('b', '2'))->toBe([0, false])
        ->and($table->find('a', '1'))->toBe([3, true])
        ->and($table->get(3))->toBe(['a', '1'])
        ->and($table->get(4))->toBeNull()
        ->and($table->get(0))->toBeNull();

    $table->resize(34);

    expect($table->entries())->toBe([['d', '1']])
        ->and($table->find('a', '1'))->toBe([0, false])
        ->and($table->find('d', '9'))->toBe([1, false]);
});

it('tells the name of a dynamic table entry from the start of its value', function (): void {
    $table = new DynamicTable(4096);
    $table->add("a\0b", 'c');
    $table->add('1', ':xy');

    expect($table->find('a', "b\0c"))->toBe([0, false])
        ->and($table->find('1:', 'xy'))->toBe([0, false])
        ->and($table->find("a\0b", 'c'))->toBe([2, true])
        ->and($table->find('1', ':xy'))->toBe([1, true]);
});

it('holds no more memory for a dynamic table that many entries have passed through', function (): void {
    $table = new DynamicTable(4096);
    $table->find('name', 'value');

    for ($i = 0; $i < 2000; ++$i) {
        $table->add('name', 'value ' . ($i % 1000));
    }

    $before = memory_get_usage();

    for ($i = 0; $i < 200_000; ++$i) {
        $table->add('name', 'value ' . ($i % 1000));
    }

    expect(memory_get_usage() - $before)->toBeLessThan(65_536)
        ->and($table->find('name', 'value 999'))->toBe([1, true])
        ->and($table->find('name', 'value 0'))->toBe([1, false])
        ->and($table->count())->toBeLessThan(128);
});

it('encodes what it decodes, shorter the second time', function () use ($requests): void {
    $encoder = new Hpack();
    $decoder = new Hpack();
    $lengths = [];

    foreach ([...$requests, $requests[1]] as $fields) {
        $block = $encoder->encode($fields);
        $lengths[] = strlen($block);

        expect($decoder->decode($block))->toBe($fields);
    }

    expect($lengths[3])->toBeLessThan($lengths[1]);
});

it('never indexes credentials', function (): void {
    $encoder = new Hpack();
    $fields = [['authorization', 'Bearer abc'], ['cookie', 'a=b'], ['x-api-key', 'k1'], ['x-plain', 'v']];
    $first = $encoder->encode($fields);
    $second = $encoder->encode($fields);
    $decoder = new Hpack();

    expect(ord($first[0]) & 0xf0)->toBe(0x10)
        ->and($decoder->decode($first))->toBe($fields)
        ->and($decoder->decode($second))->toBe($fields)
        ->and(strlen($second))->toBe(strlen($first) - strlen(new Hpack()->encode([['x-plain', 'v']])) + 1)
        ->and(Redaction::sensitive('X-Session-Id'))->toBeTrue()
        ->and(Redaction::sensitive('accept'))->toBeFalse();
});

it('never indexes the credential headers it is given', function (): void {
    $encoder = new Hpack(credentials: ['x-jfrog-art-api']);
    $fields = [['x-jfrog-art-api', 'k1']];
    $literal = "\x10" . Primitives::string('x-jfrog-art-api') . Primitives::string('k1');
    $plain = new Hpack();

    expect($encoder->encode($fields))->toBe($literal)
        ->and($encoder->encode($fields))->toBe($literal)
        ->and(new Hpack()->decode($literal))->toBe($fields)
        ->and(ord($plain->encode($fields)[0]))->toBe(0x40)
        ->and(strlen($plain->encode($fields)))->toBe(1);
});

it('keeps credentials never indexed after it has seen many other header names', function (): void {
    $encoder = new Hpack(credentials: ['x-jfrog-art-api']);

    for ($name = 0; $name < 300; ++$name) {
        $encoder->encode([['x-name-' . $name, 'v']]);
    }

    $fields = [['authorization', 'Bearer abc'], ['x-jfrog-art-api', 'k1']];
    $block = $encoder->encode($fields);
    $again = $encoder->encode($fields);

    expect(ord($block[0]) & 0xf0)->toBe(0x10)
        ->and(new Hpack()->decode($block))->toBe($fields)
        ->and($block)->toContain("\x10" . Primitives::string('x-jfrog-art-api') . Primitives::string('k1'))
        ->and($again)->toBe($block);
});

it('tells the decoder when the peer shrinks its table', function () use ($requests): void {
    $unchanged = new Hpack();
    $unchanged->resize(65_536);

    expect(bin2hex($unchanged->encode([[':method', 'GET']])))->toBe('82');

    $encoder = new Hpack();
    $decoder = new Hpack();
    $decoder->decode($encoder->encode($requests[2]));
    $encoder->resize(0);
    $block = $encoder->encode($requests[2]);

    expect(bin2hex($block[0]))->toBe('20')
        ->and($decoder->decode($block))->toBe($requests[2])
        ->and($decoder->decode($encoder->encode($requests[2])))->toBe($requests[2]);

    $encoder->resize(8192);

    expect(bin2hex(substr($encoder->encode([[':method', 'GET']]), 0, 3)))->toBe('3fe11f');
});

it('indexes pseudo-headers whose names look like credentials', function (): void {
    $encoder = new Hpack();
    $encoder->encode([[':authority', 'api.example.com']]);

    expect(strlen($encoder->encode([[':authority', 'api.example.com']])))->toBe(1);
});

it('signals the smallest table size the peer asked for between two blocks', function (): void {
    $encoder = new Hpack();
    $encoder->encode([['x-a', 'b']]);
    $encoder->resize(0);
    $encoder->resize(4096);
    $block = $encoder->encode([['x-a', 'b']]);
    $decoder = new Hpack();

    expect(bin2hex(substr($block, 0, 4)))->toBe('203fe11f')
        ->and($decoder->decode($block))->toBe([['x-a', 'b']]);
});

it('does not index a field too large for most of the table', function (): void {
    $encoder = new Hpack();
    $small = $encoder->encode([['x-small', 'v']]);
    $large = [['x-large', str_repeat('l', 3_100)]];
    $first = $encoder->encode($large);

    expect(strlen($encoder->encode($large)))->toBe(strlen($first))
        ->and(strlen($encoder->encode([['x-small', 'v']])))->toBe(1)
        ->and(strlen($small))->toBeGreaterThan(1);
});

it('refuses malformed HPACK blocks', function (string $block, int $tableSize, string $message): void {
    $error = hpackFailure($block, $tableSize);

    expect($error?->error)->toBe(ErrorCode::CompressionError)
        ->and($error?->getMessage())->toContain($message);
})->with([
    'index 0' => ["\x80", 4096, 'index 0'],
    'an index past both tables' => ["\xbe", 4096, 'index 62'],
    'a literal whose name index is past both tables' => ["\x7f\x00\x01a", 4096, 'index 63'],
    'a size update above the advertised size' => ["\x3f\xe2\x1f", 4096, '4097'],
    'a size update after a field' => ["\x82\x20", 4096, 'size update'],
    'a truncated literal' => ["\x40\x05ab", 4096, 'cut short'],
]);

it('stops collecting a header list past the size limit but keeps its table in step', function (): void {
    $encoder = new Hpack();
    $decoder = new Hpack(maxListSize: 100);
    $big = [['x-a', str_repeat('a', 60)], ['x-b', str_repeat('b', 60)]];

    expect($decoder->decode($encoder->encode($big)))->toBeNull()
        ->and($decoder->decode($encoder->encode([['x-a', str_repeat('a', 60)]])))->toBe([['x-a', str_repeat('a', 60)]]);
});

it('round-trips random header lists', function (): void {
    $random = new Randomizer(new Mt19937(7));
    $encoder = new Hpack();
    $decoder = new Hpack();

    for ($list = 1; $list <= 50; ++$list) {
        $fields = [];

        for ($i = $random->getInt(0, 30); $i > 0; --$i) {
            $name = $random->getInt(0, 1) === 0
                ? ['accept', 'cache-control', ':path', 'user-agent', 'x-trace'][$random->getInt(0, 4)]
                : 'x-' . bin2hex($random->getBytes($random->getInt(1, 6)));
            $size = $random->getInt(0, 200);
            $fields[] = [$name, $size === 0 ? '' : $random->getBytes($size)];
        }

        expect($decoder->decode($encoder->encode($fields)))->toBe($fields);
    }
});

it('reports a malformed block as a compression error with the HPACK block named', function (string $hex, string $message): void {
    $error = null;

    try {
        new Hpack()->decode((string) hex2bin($hex));
    } catch (ProtocolError $caught) {
        $error = $caught;
    }

    expect($error?->error)->toBe(ErrorCode::CompressionError)
        ->and($error?->stream)->toBeNull()
        ->and($error?->getMessage())->toBe($message);
})->with([
    'an integer cut short' => ['ff', 'the HPACK block cannot be decoded because an integer is cut short'],
    'a string cut short' => ['400a6162', 'the HPACK block cannot be decoded because a string is cut short'],
    'an endless integer' => ['ff' . str_repeat('80', 10) . '00', 'the HPACK block cannot be decoded because an integer is encoded in too many bytes'],
    'an integer past 2^31 - 1' => ['ffffffffff0f', 'the HPACK block cannot be decoded because an integer is larger than 2^31 - 1'],
    'a Huffman string with the end-of-string symbol' => ['4084ffffffff', 'the HPACK block cannot be decoded because a Huffman string contains the end-of-string symbol'],
    'a Huffman string with invalid padding' => ['408118' . '00', 'the HPACK block cannot be decoded because a Huffman string has invalid padding'],
]);

it('reports a string past the list size limit with the HPACK block named', function (): void {
    $block = "\x40" . Primitives::string(str_repeat("\x00", 20)) . Primitives::string('v');
    $error = null;

    try {
        new Hpack(maxListSize: 10)->decode($block);
    } catch (ProtocolError $caught) {
        $error = $caught;
    }

    expect($error?->getMessage())->toBe('the HPACK block cannot be decoded because a string is longer than 10 bytes');
});
