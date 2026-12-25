<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Quic\Php\Keys;
use PsrComponents\Http\Client\Internal\Quic\Php\Packet;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();
    static $keys = Keys::derive(CipherSuite::Aes128GcmSha256, '12345678901234567890123456789012');

    $shortLength = ord($input[0] ?? "\0") % 21;
    $datagram = substr($input, 1);
    $total = 0;

    foreach (Packets::split($datagram, $shortLength) as $packet) {
        $total += strlen($packet);
        $peeked = Packets::peek($packet, $shortLength);

        if (!is_array($peeked) || !$peeked[0] instanceof PacketType) {
            throw new LogicException('A packet the splitter returned must peek as a known type.');
        }

        try {
            $opened = Packets::open($packet, $keys, 0, $shortLength);
        } catch (ProtocolError) {
            continue;
        }

        if ($opened !== null && !$opened instanceof Packet) {
            throw new LogicException('open() returned something other than a Packet or null.');
        }

        Packets::retry($packet);
        Packets::versions($packet);
    }

    if ($total > strlen($datagram)) {
        throw new LogicException('The splitter returned more bytes than the datagram held.');
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(65_527);
