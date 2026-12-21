<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\Php\Wire;
use PsrComponents\Http\Client\Internal\Quic\VarInt;

function quicParam(int $id, string $value): string
{
    return VarInt::encode($id) . Wire::vector($value);
}

function quicIntParam(int $id, int $value): string
{
    return quicParam($id, VarInt::encode($value));
}

function quicParseCode(string $bytes): int
{
    try {
        TransportParameters::parseFromServer($bytes);
    } catch (ProtocolError $error) {
        return $error->getCode();
    }

    return -1;
}

it('encodes our client parameters and reads them back', function (): void {
    $scid = str_repeat("\x07", 8);
    $parameters = TransportParameters::client($scid);

    expect($parameters->maxIdleTimeout)->toBe(30_000)
        ->and($parameters->initialMaxData)->toBe(16_777_216)
        ->and($parameters->initialMaxStreamDataBidiLocal)->toBe(4_194_304)
        ->and($parameters->initialMaxStreamDataBidiRemote)->toBe(0)
        ->and($parameters->initialMaxStreamDataUni)->toBe(1_048_576)
        ->and($parameters->initialMaxStreamsBidi)->toBe(0)
        ->and($parameters->initialMaxStreamsUni)->toBe(16)
        ->and($parameters->ackDelayExponent)->toBe(3)
        ->and($parameters->maxAckDelay)->toBe(25)
        ->and($parameters->activeConnectionIdLimit)->toBe(4)
        ->and($parameters->disableActiveMigration)->toBeFalse()
        ->and($parameters->initialSourceConnectionId)->toBe($scid)
        ->and(TransportParameters::parseFromServer($parameters->encode()))->toEqual($parameters);
});

it('parses a server set carrying every parameter', function (): void {
    $odcid = str_repeat("\x01", 8);
    $iscid = str_repeat("\x02", 4);
    $retry = str_repeat("\x03", 20);
    $token = str_repeat("\x04", 16);
    $preferred = str_repeat("\x05", 41);

    $parameters = TransportParameters::parseFromServer(
        quicParam(0x00, $odcid)
        . quicIntParam(0x01, 60_000)
        . quicParam(0x02, $token)
        . quicIntParam(0x03, 1_200)
        . quicIntParam(0x04, 1_000_000)
        . quicIntParam(0x05, 100)
        . quicIntParam(0x06, 200)
        . quicIntParam(0x07, 300)
        . quicIntParam(0x08, 100)
        . quicIntParam(0x09, 3)
        . quicIntParam(0x0a, 20)
        . quicIntParam(0x0b, 16_383)
        . quicParam(0x0c, '')
        . quicParam(0x0d, $preferred)
        . quicIntParam(0x0e, 8)
        . quicParam(0x0f, $iscid)
        . quicParam(0x10, $retry),
    );

    expect($parameters->originalDestinationConnectionId)->toBe($odcid)
        ->and($parameters->maxIdleTimeout)->toBe(60_000)
        ->and($parameters->statelessResetToken)->toBe($token)
        ->and($parameters->maxUdpPayloadSize)->toBe(1_200)
        ->and($parameters->initialMaxData)->toBe(1_000_000)
        ->and($parameters->initialMaxStreamDataBidiLocal)->toBe(100)
        ->and($parameters->initialMaxStreamDataBidiRemote)->toBe(200)
        ->and($parameters->initialMaxStreamDataUni)->toBe(300)
        ->and($parameters->initialMaxStreamsBidi)->toBe(100)
        ->and($parameters->initialMaxStreamsUni)->toBe(3)
        ->and($parameters->ackDelayExponent)->toBe(20)
        ->and($parameters->maxAckDelay)->toBe(16_383)
        ->and($parameters->disableActiveMigration)->toBeTrue()
        ->and($parameters->preferredAddress)->toBe($preferred)
        ->and($parameters->activeConnectionIdLimit)->toBe(8)
        ->and($parameters->initialSourceConnectionId)->toBe($iscid)
        ->and($parameters->retrySourceConnectionId)->toBe($retry);
});

it('round-trips a set carrying every optional parameter', function (): void {
    $parameters = new TransportParameters(
        originalDestinationConnectionId: str_repeat("\x01", 8),
        maxIdleTimeout: 1_000,
        statelessResetToken: str_repeat("\x02", 16),
        maxUdpPayloadSize: 1_500,
        initialMaxData: 5,
        initialMaxStreamDataBidiLocal: 6,
        initialMaxStreamDataBidiRemote: 7,
        initialMaxStreamDataUni: 8,
        initialMaxStreamsBidi: 9,
        initialMaxStreamsUni: 10,
        ackDelayExponent: 4,
        maxAckDelay: 30,
        disableActiveMigration: true,
        preferredAddress: str_repeat("\x03", 41),
        activeConnectionIdLimit: 8,
        initialSourceConnectionId: str_repeat("\x04", 8),
        retrySourceConnectionId: str_repeat("\x05", 8),
    );

    expect(TransportParameters::parseFromServer($parameters->encode()))->toEqual($parameters);
});

it('uses the RFC defaults for absent parameters', function (): void {
    $parameters = TransportParameters::parseFromServer('');

    expect($parameters->maxUdpPayloadSize)->toBe(65_527)
        ->and($parameters->ackDelayExponent)->toBe(3)
        ->and($parameters->maxAckDelay)->toBe(25)
        ->and($parameters->activeConnectionIdLimit)->toBe(2)
        ->and($parameters->maxIdleTimeout)->toBe(0)
        ->and($parameters->initialMaxData)->toBe(0)
        ->and($parameters->initialMaxStreamsBidi)->toBe(0)
        ->and($parameters->initialMaxStreamsUni)->toBe(0)
        ->and($parameters->disableActiveMigration)->toBeFalse()
        ->and($parameters->originalDestinationConnectionId)->toBeNull()
        ->and($parameters->initialSourceConnectionId)->toBeNull()
        ->and($parameters->retrySourceConnectionId)->toBeNull()
        ->and($parameters->statelessResetToken)->toBeNull()
        ->and($parameters->preferredAddress)->toBeNull();
});

it('accepts values at the limit', function (string $bytes): void {
    expect(quicParseCode($bytes))->toBe(-1);
})->with([
    'max_udp_payload_size 1200' => [quicIntParam(0x03, 1_200)],
    'ack_delay_exponent 20' => [quicIntParam(0x0a, 20)],
    'max_ack_delay 2^14 - 1' => [quicIntParam(0x0b, 16_383)],
    'active_connection_id_limit 2' => [quicIntParam(0x0e, 2)],
    'initial_max_streams_bidi 2^60' => [quicIntParam(0x08, 1 << 60)],
    'initial_max_streams_uni 2^60' => [quicIntParam(0x09, 1 << 60)],
    'connection id of 20 bytes' => [quicParam(0x0f, str_repeat('a', 20))],
    'empty connection id' => [quicParam(0x00, '')],
]);

it('rejects values past the limit with TRANSPORT_PARAMETER_ERROR', function (string $bytes): void {
    expect(quicParseCode($bytes))->toBe(TransportError::TransportParameterError->value)
        ->and(TransportError::TransportParameterError->value)->toBe(0x08);
})->with([
    'duplicate id' => [quicIntParam(0x04, 1) . quicIntParam(0x04, 2)],
    'duplicate unknown id' => [quicParam(0x40, 'a') . quicParam(0x40, 'b')],
    'value longer than its length' => [VarInt::encode(0x04) . Wire::vector("\x80\x00")],
    'length beyond the data' => [VarInt::encode(0x04) . VarInt::encode(9) . "\x01"],
    'truncated header' => [VarInt::encode(0x04)],
    'trailing bytes in an integer' => [quicParam(0x04, "\x01\x01")],
    'max_udp_payload_size 1199' => [quicIntParam(0x03, 1_199)],
    'ack_delay_exponent 21' => [quicIntParam(0x0a, 21)],
    'max_ack_delay 2^14' => [quicIntParam(0x0b, 16_384)],
    'active_connection_id_limit 1' => [quicIntParam(0x0e, 1)],
    'initial_max_streams_bidi 2^60 + 1' => [quicIntParam(0x08, (1 << 60) + 1)],
    'initial_max_streams_uni 2^60 + 1' => [quicIntParam(0x09, (1 << 60) + 1)],
    'stateless reset token of 15 bytes' => [quicParam(0x02, str_repeat('a', 15))],
    'stateless reset token of 17 bytes' => [quicParam(0x02, str_repeat('a', 17))],
    'original_destination_connection_id of 21 bytes' => [quicParam(0x00, str_repeat('a', 21))],
    'initial_source_connection_id of 21 bytes' => [quicParam(0x0f, str_repeat('a', 21))],
    'retry_source_connection_id of 21 bytes' => [quicParam(0x10, str_repeat('a', 21))],
    'disable_active_migration with a value' => [quicParam(0x0c, 'a')],
]);

it('skips unknown and reserved parameters', function (): void {
    $parameters = TransportParameters::parseFromServer(
        quicParam(0x40, 'unknown')
        . quicParam(31 * 3 + 27, 'reserved')
        . quicParam(27, 'reserved')
        . quicIntParam(0x04, 99),
    );

    expect($parameters->initialMaxData)->toBe(99);
});

it('validates a server set against the connection ids we saw', function (): void {
    $odcid = str_repeat("\x01", 8);
    $scid = str_repeat("\x02", 8);
    $retry = str_repeat("\x03", 8);
    $base = quicParam(0x00, $odcid) . quicParam(0x0f, $scid);

    TransportParameters::parseFromServer($base)->validateServer($odcid, $scid, null);
    TransportParameters::parseFromServer($base . quicParam(0x10, $retry) . quicParam(0x0d, 'ignored'))->validateServer($odcid, $scid, $retry);

    expect(true)->toBeTrue();
});

it('rejects a server set that fails RFC 9000 section 7.3', function (string $bytes, ?string $retry): void {
    $odcid = str_repeat("\x01", 8);
    $scid = str_repeat("\x02", 8);
    $parameters = TransportParameters::parseFromServer($bytes);

    try {
        $parameters->validateServer($odcid, $scid, $retry);
    } catch (ProtocolError $error) {
        expect($error->getCode())->toBe(0x08);

        return;
    }

    throw new RuntimeException('validateServer accepted the set');
})->with([
    'missing original_destination_connection_id' => [quicParam(0x0f, str_repeat("\x02", 8)), null],
    'wrong original_destination_connection_id' => [quicParam(0x00, str_repeat("\x09", 8)) . quicParam(0x0f, str_repeat("\x02", 8)), null],
    'missing initial_source_connection_id' => [quicParam(0x00, str_repeat("\x01", 8)), null],
    'wrong initial_source_connection_id' => [quicParam(0x00, str_repeat("\x01", 8)) . quicParam(0x0f, str_repeat("\x09", 8)), null],
    'retry_source_connection_id without a retry' => [quicParam(0x00, str_repeat("\x01", 8)) . quicParam(0x0f, str_repeat("\x02", 8)) . quicParam(0x10, str_repeat("\x03", 8)), null],
    'missing retry_source_connection_id after a retry' => [quicParam(0x00, str_repeat("\x01", 8)) . quicParam(0x0f, str_repeat("\x02", 8)), str_repeat("\x03", 8)],
    'wrong retry_source_connection_id' => [quicParam(0x00, str_repeat("\x01", 8)) . quicParam(0x0f, str_repeat("\x02", 8)) . quicParam(0x10, str_repeat("\x09", 8)), str_repeat("\x03", 8)],
]);
