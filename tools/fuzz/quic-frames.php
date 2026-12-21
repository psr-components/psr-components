<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Quic\Php\FrameCodec;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();
    static $types = [PacketType::Initial, PacketType::Handshake, PacketType::OneRtt];

    $type = $types[ord($input[0] ?? "\0") % 3];

    try {
        $frames = FrameCodec::parse(substr($input, 1), $type);
    } catch (ProtocolError) {
        return;
    }

    $encoded = implode('', array_map(FrameCodec::encode(...), $frames));

    if (implode('', array_map(FrameCodec::encode(...), FrameCodec::parse($encoded, $type))) !== $encoded) {
        throw new LogicException('Re-encoding parsed frames and parsing them again must give the same frames.');
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(4096);
