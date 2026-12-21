<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Http3\Frame;
use PsrComponents\Http\Client\Internal\Http3\FrameReader;
use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\FrameType;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/**
 * @param list<int> $sizes
 *
 * @return array{frames: list<array{int, string}>, error: array{ErrorCode, string}|null, midFrame: bool}
 */
$read = static function (string $bytes, array $sizes, bool $control): array {
    $reader = new FrameReader(4096);
    $headers = [];

    for ($start = 0; $sizes === [];) {
        $cursor = $start;
        $type = VarInt::read($bytes, $cursor);
        $typeEnd = $cursor;
        $length = $type === null ? null : VarInt::read($bytes, $cursor);

        if ($type === null || $length === null) {
            break;
        }

        if ($type !== FrameType::DATA && FrameType::known($type)) {
            $headers[] = [$start, $cursor - $start, $typeEnd - $start === VarInt::length($type) && $cursor - $typeEnd === VarInt::length($length)];
        }

        $start = $cursor + $length;
    }

    $seen = [];
    $complete = 0;
    $offset = 0;
    $step = 0;

    try {
        while ($offset < strlen($bytes)) {
            $size = $sizes === [] ? strlen($bytes) : $sizes[$step++ % count($sizes)];
            $reader->push(substr($bytes, $offset, $size));
            $offset += $size;

            while (($frame = $reader->next()) instanceof Frame) {
                $last = count($seen) - 1;

                if ($frame->type === FrameType::DATA && $last >= 0 && $seen[$last][0] === FrameType::DATA) {
                    $seen[$last][1] .= $frame->payload;

                    continue;
                }

                if ($frame->type !== FrameType::DATA) {
                    $again = new FrameReader(4096);
                    $again->push(Frames::encode($frame->type, $frame->payload));
                    $copy = $again->next();

                    if ($sizes === []) {
                        [$start, $header, $minimal] = $headers[$complete++];
                        $encoded = Frames::encode($frame->type, $frame->payload);

                        if ($minimal && $encoded !== substr($bytes, $start, $header + strlen($frame->payload))) {
                            throw new LogicException('Encoding a minimally encoded frame must give the bytes it was read from.');
                        }
                    }

                    if (!$copy instanceof Frame || $copy->type !== $frame->type || $copy->payload !== $frame->payload || $again->midFrame()) {
                        throw new LogicException('Encoding a frame and reading it again must give the same frame.');
                    }

                    if ($control) {
                        match ($frame->type) {
                            FrameType::SETTINGS => Frames::parseSettings($frame->payload),
                            FrameType::GOAWAY => Frames::parseGoaway($frame->payload),
                            default => null,
                        };
                    }
                }

                $seen[] = [$frame->type, $frame->payload];
            }
        }
    } catch (ProtocolError $error) {
        return ['frames' => $seen, 'error' => [$error->error, $error->getMessage()], 'midFrame' => false];
    }

    return ['frames' => $seen, 'error' => null, 'midFrame' => $reader->midFrame()];
};

/** @var Config $config */
$config->setTarget(static function (string $input) use ($read): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $control = (ord($input[0] ?? "\0") & 1) === 1;
    $bytes = substr($input, 1);
    $sizes = array_map(static fn(string $byte): int => (ord($byte) % 17) + 1, str_split(substr($bytes, 0, 8)));

    $pieces = $read($bytes, $sizes, $control);
    $whole = $read($bytes, [], $control);

    if ($pieces['error'] !== $whole['error']) {
        throw new LogicException('Frames read from pieces must fail with the same protocol error as frames read from the whole input, or neither may fail.');
    }

    $yielded = $whole['error'] === null ? null : min(count($pieces['frames']), count($whole['frames']));

    if (array_slice($pieces['frames'], 0, $yielded) !== array_slice($whole['frames'], 0, $yielded) || $pieces['midFrame'] !== $whole['midFrame']) {
        throw new LogicException('Frames read from pieces must equal frames read from the whole input, up to the protocol error when there is one.');
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(4096);
