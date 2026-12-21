<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
enum TransportError: int
{
    case NoError = 0x00;
    case InternalError = 0x01;
    case ConnectionRefused = 0x02;
    case FlowControlError = 0x03;
    case StreamLimitError = 0x04;
    case StreamStateError = 0x05;
    case FinalSizeError = 0x06;
    case FrameEncodingError = 0x07;
    case TransportParameterError = 0x08;
    case ConnectionIdLimitError = 0x09;
    case ProtocolViolation = 0x0a;
    case InvalidToken = 0x0b;
    case ApplicationError = 0x0c;
    case CryptoBufferExceeded = 0x0d;
    case KeyUpdateError = 0x0e;
    case AeadLimitReached = 0x0f;
    case NoViablePath = 0x10;

    public function label(): string
    {
        return match ($this) {
            self::NoError => 'NO_ERROR',
            self::InternalError => 'INTERNAL_ERROR',
            self::ConnectionRefused => 'CONNECTION_REFUSED',
            self::FlowControlError => 'FLOW_CONTROL_ERROR',
            self::StreamLimitError => 'STREAM_LIMIT_ERROR',
            self::StreamStateError => 'STREAM_STATE_ERROR',
            self::FinalSizeError => 'FINAL_SIZE_ERROR',
            self::FrameEncodingError => 'FRAME_ENCODING_ERROR',
            self::TransportParameterError => 'TRANSPORT_PARAMETER_ERROR',
            self::ConnectionIdLimitError => 'CONNECTION_ID_LIMIT_ERROR',
            self::ProtocolViolation => 'PROTOCOL_VIOLATION',
            self::InvalidToken => 'INVALID_TOKEN',
            self::ApplicationError => 'APPLICATION_ERROR',
            self::CryptoBufferExceeded => 'CRYPTO_BUFFER_EXCEEDED',
            self::KeyUpdateError => 'KEY_UPDATE_ERROR',
            self::AeadLimitReached => 'AEAD_LIMIT_REACHED',
            self::NoViablePath => 'NO_VIABLE_PATH',
        };
    }
}
