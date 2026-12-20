<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $codec = new Frames();
    $offset = 0;

    try {
        while (($frame = $codec->decode($input, $offset, 16_384)) instanceof Frame) {
            match ($frame->type) {
                FrameType::Data, FrameType::Headers => Frames::unpad($frame),
                FrameType::Settings => Frames::parseSettings($frame),
                FrameType::WindowUpdate => Frames::parseWindowUpdate($frame),
                FrameType::RstStream => Frames::parseRst($frame),
                FrameType::Goaway => Frames::parseGoaway($frame),
                default => null,
            };

            $copy = $codec->encode($frame);
            $start = 0;
            $again = $codec->decode($copy, $start, 16_384);

            if ($frame->type instanceof FrameType && [$again?->type, $again?->flags, $again?->stream, $again?->payload] !== [$frame->type, $frame->flags, $frame->stream, $frame->payload]) {
                throw new LogicException('A decoded frame did not survive a round trip through the encoder.');
            }
        }
    } catch (ProtocolError) {
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(20_000);
