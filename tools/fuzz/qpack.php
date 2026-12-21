<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
use PsrComponents\Http\Client\Internal\Http3\Qpack\DecoderInstructions;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
use PsrComponents\Http\Client\Internal\Http3\Qpack\EncoderInstructions;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $parts = explode("\xff", $input, 2);
    $instructions = $parts[1] ?? '';
    $decoder = new Decoder(maxSize: 8192);
    $encoder = new Encoder();

    foreach (explode("\xfe", $parts[0], 4) as $section) {
        try {
            $fields = $decoder->decode($section);
        } catch (ProtocolError) {
            continue;
        }

        if ($fields !== null && $decoder->decode($encoder->encode($fields)) !== $fields) {
            throw new LogicException('Encoding decoded fields and decoding them again must give the same fields.');
        }
    }

    $half = intdiv(strlen($instructions), 2);
    $pieces = [substr($instructions, 0, $half), substr($instructions, $half)];

    try {
        $encoderInstructions = new EncoderInstructions();

        foreach ($pieces as $piece) {
            $encoderInstructions->feed($piece);
        }
    } catch (ProtocolError) {
    }

    try {
        $decoderInstructions = new DecoderInstructions();

        foreach ($pieces as $piece) {
            $decoderInstructions->feed($piece);
        }
    } catch (ProtocolError) {
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(4096);
