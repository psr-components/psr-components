<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\VarInt;

/**
 * @internal
 */
final readonly class TransportParameters
{
    private const int MAX_STREAMS = 1 << 60;

    public function __construct(
        public ?string $originalDestinationConnectionId = null,
        public int $maxIdleTimeout = 0,
        public ?string $statelessResetToken = null,
        public int $maxUdpPayloadSize = 65_527,
        public int $initialMaxData = 0,
        public int $initialMaxStreamDataBidiLocal = 0,
        public int $initialMaxStreamDataBidiRemote = 0,
        public int $initialMaxStreamDataUni = 0,
        public int $initialMaxStreamsBidi = 0,
        public int $initialMaxStreamsUni = 0,
        public int $ackDelayExponent = 3,
        public int $maxAckDelay = 25,
        public bool $disableActiveMigration = false,
        public ?string $preferredAddress = null,
        public int $activeConnectionIdLimit = 2,
        public ?string $initialSourceConnectionId = null,
        public ?string $retrySourceConnectionId = null,
    ) {}

    public static function client(string $sourceConnectionId): self
    {
        return new self(
            maxIdleTimeout: 30_000,
            initialMaxData: 16_777_216,
            initialMaxStreamDataBidiLocal: 4_194_304,
            initialMaxStreamDataBidiRemote: 0,
            initialMaxStreamDataUni: 1_048_576,
            initialMaxStreamsBidi: 0,
            initialMaxStreamsUni: 16,
            ackDelayExponent: 3,
            maxAckDelay: 25,
            activeConnectionIdLimit: 4,
            initialSourceConnectionId: $sourceConnectionId,
        );
    }

    public static function parseFromServer(string $bytes): self
    {
        $buffer = new Buffer($bytes, TransportError::TransportParameterError);
        $originalDestinationConnectionId = null;
        $maxIdleTimeout = 0;
        $statelessResetToken = null;
        $maxUdpPayloadSize = 65_527;
        $initialMaxData = 0;
        $initialMaxStreamDataBidiLocal = 0;
        $initialMaxStreamDataBidiRemote = 0;
        $initialMaxStreamDataUni = 0;
        $initialMaxStreamsBidi = 0;
        $initialMaxStreamsUni = 0;
        $ackDelayExponent = 3;
        $maxAckDelay = 25;
        $disableActiveMigration = false;
        $preferredAddress = null;
        $activeConnectionIdLimit = 2;
        $initialSourceConnectionId = null;
        $retrySourceConnectionId = null;
        $seen = [];

        while (!$buffer->done()) {
            $id = $buffer->varint();
            $value = $buffer->bytes($buffer->varint());

            if (isset($seen[$id])) {
                throw self::invalid(sprintf('Transport parameter 0x%x appears twice; close the connection.', $id));
            }

            $seen[$id] = true;

            switch ($id) {
                case 0x00:
                    $originalDestinationConnectionId = self::connectionId($id, $value);

                    break;

                case 0x01:
                    $maxIdleTimeout = self::integer($id, $value);

                    break;

                case 0x02:
                    if (strlen($value) !== 16) {
                        throw self::invalid(sprintf('stateless_reset_token is %d bytes, not 16; close the connection.', strlen($value)));
                    }

                    $statelessResetToken = $value;

                    break;

                case 0x03:
                    $maxUdpPayloadSize = self::bounded($id, $value, 1_200, Wire::MAX_VARINT, 'max_udp_payload_size');

                    break;

                case 0x04:
                    $initialMaxData = self::integer($id, $value);

                    break;

                case 0x05:
                    $initialMaxStreamDataBidiLocal = self::integer($id, $value);

                    break;

                case 0x06:
                    $initialMaxStreamDataBidiRemote = self::integer($id, $value);

                    break;

                case 0x07:
                    $initialMaxStreamDataUni = self::integer($id, $value);

                    break;

                case 0x08:
                    $initialMaxStreamsBidi = self::bounded($id, $value, 0, self::MAX_STREAMS, 'initial_max_streams_bidi');

                    break;

                case 0x09:
                    $initialMaxStreamsUni = self::bounded($id, $value, 0, self::MAX_STREAMS, 'initial_max_streams_uni');

                    break;

                case 0x0a:
                    $ackDelayExponent = self::bounded($id, $value, 0, 20, 'ack_delay_exponent');

                    break;

                case 0x0b:
                    $maxAckDelay = self::bounded($id, $value, 0, 16_383, 'max_ack_delay');

                    break;

                case 0x0c:
                    if ($value !== '') {
                        throw self::invalid('disable_active_migration carries a value; close the connection.');
                    }

                    $disableActiveMigration = true;

                    break;

                case 0x0d:
                    $preferredAddress = $value;

                    break;

                case 0x0e:
                    $activeConnectionIdLimit = self::bounded($id, $value, 2, Wire::MAX_VARINT, 'active_connection_id_limit');

                    break;

                case 0x0f:
                    $initialSourceConnectionId = self::connectionId($id, $value);

                    break;

                case 0x10:
                    $retrySourceConnectionId = self::connectionId($id, $value);

                    break;

                default:
                    break;
            }
        }

        return new self(originalDestinationConnectionId: $originalDestinationConnectionId, maxIdleTimeout: $maxIdleTimeout, statelessResetToken: $statelessResetToken, maxUdpPayloadSize: $maxUdpPayloadSize, initialMaxData: $initialMaxData, initialMaxStreamDataBidiLocal: $initialMaxStreamDataBidiLocal, initialMaxStreamDataBidiRemote: $initialMaxStreamDataBidiRemote, initialMaxStreamDataUni: $initialMaxStreamDataUni, initialMaxStreamsBidi: $initialMaxStreamsBidi, initialMaxStreamsUni: $initialMaxStreamsUni, ackDelayExponent: $ackDelayExponent, maxAckDelay: $maxAckDelay, disableActiveMigration: $disableActiveMigration, preferredAddress: $preferredAddress, activeConnectionIdLimit: $activeConnectionIdLimit, initialSourceConnectionId: $initialSourceConnectionId, retrySourceConnectionId: $retrySourceConnectionId);
    }

    public function encode(): string
    {
        $defaults = new self();
        $out = '';

        if ($this->originalDestinationConnectionId !== null) {
            $out .= self::entry(0x00, $this->originalDestinationConnectionId);
        }

        $out .= self::integerEntry(0x01, $this->maxIdleTimeout, $defaults->maxIdleTimeout);

        if ($this->statelessResetToken !== null) {
            $out .= self::entry(0x02, $this->statelessResetToken);
        }

        $out .= self::integerEntry(0x03, $this->maxUdpPayloadSize, $defaults->maxUdpPayloadSize);
        $out .= self::integerEntry(0x04, $this->initialMaxData, $defaults->initialMaxData);
        $out .= self::integerEntry(0x05, $this->initialMaxStreamDataBidiLocal, $defaults->initialMaxStreamDataBidiLocal);
        $out .= self::integerEntry(0x06, $this->initialMaxStreamDataBidiRemote, $defaults->initialMaxStreamDataBidiRemote);
        $out .= self::integerEntry(0x07, $this->initialMaxStreamDataUni, $defaults->initialMaxStreamDataUni);
        $out .= self::integerEntry(0x08, $this->initialMaxStreamsBidi, $defaults->initialMaxStreamsBidi);
        $out .= self::integerEntry(0x09, $this->initialMaxStreamsUni, $defaults->initialMaxStreamsUni);
        $out .= self::integerEntry(0x0a, $this->ackDelayExponent, $defaults->ackDelayExponent);
        $out .= self::integerEntry(0x0b, $this->maxAckDelay, $defaults->maxAckDelay);

        if ($this->disableActiveMigration) {
            $out .= self::entry(0x0c, '');
        }

        if ($this->preferredAddress !== null) {
            $out .= self::entry(0x0d, $this->preferredAddress);
        }

        $out .= self::integerEntry(0x0e, $this->activeConnectionIdLimit, $defaults->activeConnectionIdLimit);

        if ($this->initialSourceConnectionId !== null) {
            $out .= self::entry(0x0f, $this->initialSourceConnectionId);
        }

        if ($this->retrySourceConnectionId !== null) {
            $out .= self::entry(0x10, $this->retrySourceConnectionId);
        }

        return $out;
    }

    public function validateServer(string $originalDcid, string $serverScid, ?string $retryScid): void
    {
        if ($this->originalDestinationConnectionId !== $originalDcid) {
            throw self::invalid("The server's original_destination_connection_id is missing or differs from the destination connection ID of our first Initial; close the connection.");
        }

        if ($this->initialSourceConnectionId !== $serverScid) {
            throw self::invalid("The server's initial_source_connection_id is missing or differs from the source connection ID of its first Initial; close the connection.");
        }

        if ($this->retrySourceConnectionId !== $retryScid) {
            throw self::invalid("The server's retry_source_connection_id is missing, unexpected or differs from the source connection ID of its Retry; close the connection.");
        }
    }

    private static function entry(int $id, string $value): string
    {
        return VarInt::encode($id) . Wire::vector($value);
    }

    private static function integerEntry(int $id, int $value, int $default): string
    {
        return $value === $default ? '' : self::entry($id, VarInt::encode($value));
    }

    private static function integer(int $id, string $value): int
    {
        $buffer = new Buffer($value, TransportError::TransportParameterError);
        $number = $buffer->varint();

        if (!$buffer->done()) {
            throw self::invalid(sprintf('Transport parameter 0x%x has bytes after its integer; close the connection.', $id));
        }

        return $number;
    }

    private static function bounded(int $id, string $value, int $min, int $max, string $name): int
    {
        $number = self::integer($id, $value);

        if ($number < $min || $number > $max) {
            throw self::invalid(sprintf('%s is %d, outside %d to %d; close the connection.', $name, $number, $min, $max));
        }

        return $number;
    }

    private static function connectionId(int $id, string $value): string
    {
        if (strlen($value) > 20) {
            throw self::invalid(sprintf('Transport parameter 0x%x is a %d-byte connection ID, over 20; close the connection.', $id, strlen($value)));
        }

        return $value;
    }

    private static function invalid(string $reason): ProtocolError
    {
        return new ProtocolError(TransportError::TransportParameterError, $reason);
    }
}
