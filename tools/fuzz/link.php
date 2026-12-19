<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Link\Internal\Normal;
use PsrComponents\Link\Internal\Parser;
use PsrComponents\Link\Links;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    foreach ([null, 'https://example.com/a/b?q'] as $base) {
        $links = Links::from($input, $base);
        $again = Links::from((string) $links);

        $parsed = array_map(Normal::of(...), $links->getLinks());

        if (array_map(Normal::of(...), $again->getLinks()) !== $parsed) {
            throw new LogicException('Parsed links did not survive a round trip through the writer.');
        }

        if (array_map(Normal::of(...), Parser::parse($input, $base, false)) !== $parsed) {
            throw new LogicException('The regular-expression fast path and the scanner disagree.');
        }
    }
});
$config->setMaxLen(4096);
