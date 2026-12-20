<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $decode = static function (array $pieces): array {
        $decoder = new ChunkedDecoder();
        $out = '';

        try {
            foreach ($pieces as $piece) {
                $out .= $decoder->feed($piece);
            }
        } catch (Malformed) {
            return ['malformed'];
        }

        return [$out, $decoder->done(), $decoder->rest()];
    };

    $whole = $decode([$input]);

    if (isset($whole[1]) && (strlen($whole[0]) > strlen($input) || ($whole[1] && !str_ends_with($input, $whole[2])))) {
        throw new LogicException('The decoder returned more bytes than it was given, or a rest that does not end the input.');
    }

    if ($decode(str_split($input, 1 + ord($input[0] ?? "\0") % 7)) !== $whole || $decode(str_split($input)) !== $whole) {
        throw new LogicException('Feeding the bytes in pieces decoded them differently from feeding them at once.');
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(4096);
