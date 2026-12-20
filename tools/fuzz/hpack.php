<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $decoder = new Hpack(decoderTableSize: 4096, maxListSize: 8192);
    $encoder = new Hpack();
    $peer = new Hpack();

    foreach (explode("\xfe", $input, 4) as $block) {
        try {
            $fields = $decoder->decode($block);
        } catch (ProtocolError) {
            return;
        }

        if ($fields !== null && $peer->decode($encoder->encode($fields)) !== $fields) {
            throw new LogicException('A decoded header list did not survive a round trip through a long-lived encoder and decoder.');
        }

        $encoder->resize(ord($block[0] ?? "\0") * 32);
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(4096);
