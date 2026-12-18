<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    $decoder = new Hpack(decoderTableSize: 4096, maxListSize: 8192);

    foreach (explode("\xfe", $input, 3) as $block) {
        try {
            $fields = $decoder->decode($block);
        } catch (ProtocolError) {
            return;
        }

        if ($fields === null) {
            continue;
        }

        if (new Hpack()->decode(new Hpack()->encode($fields)) !== $fields) {
            throw new LogicException('A decoded header list did not survive a round trip through the encoder.');
        }
    }
});
$config->setMaxLen(4096);
