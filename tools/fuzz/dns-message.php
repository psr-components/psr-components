<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Dns\Internal\Decoder;
use PsrComponents\Dns\Internal\Encoder;
use PsrComponents\Dns\Internal\Malformed;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $peeked = Decoder::peek($input);

    try {
        $message = Decoder::message($input);
    } catch (Malformed) {
        return;
    }

    if ($peeked !== null && $peeked !== [$message->id, $message->flags, $message->name, $message->type]) {
        throw new RuntimeException('The header and the question read on their own differ from those of the whole message.');
    }

    if (Decoder::message(Encoder::message($message)) != $message) {
        throw new RuntimeException('Re-encoding a decoded message and decoding it again must give an equal message.');
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(4_096);
