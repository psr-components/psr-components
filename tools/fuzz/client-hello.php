<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Async\Internal\ClientHello;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $check = static function (?ClientHello $hello): void {
        if (!$hello instanceof ClientHello) {
            return;
        }

        if ($hello->name !== null && preg_match('/\A[a-z0-9._-]{1,253}\z/', $hello->name) !== 1) {
            throw new LogicException('A server name is not 1 to 253 bytes of lower-case letters, digits, dots, hyphens and underscores.');
        }

        foreach ($hello->protocols as $protocol) {
            if ($protocol === '' || \strlen($protocol) > 255) {
                throw new LogicException('A protocol is not 1 to 255 bytes.');
            }
        }
    };

    $span = ClientHello::span($input);

    if ($span !== null && ($span < 5 || $span > ClientHello::LONGEST)) {
        throw new LogicException('A span is outside 5 to 16,389 bytes.');
    }

    $check(ClientHello::read($input));

    if ($span !== null && $span <= \strlen($input)) {
        $check(ClientHello::read(substr($input, 0, $span)));
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(20_000);
