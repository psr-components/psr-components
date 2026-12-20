<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Message\Response;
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
        $header = (string) $links;
        $again = Links::from($header);

        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $header) === 1) {
            throw new LogicException('The written header holds a control character.');
        }

        if ($links->addTo(new Response())->getHeaderLine('Link') !== $header) {
            throw new LogicException('addTo() did not add the written header.');
        }

        $parsed = array_map(Normal::of(...), $links->getLinks());

        if (array_map(Normal::of(...), $again->getLinks()) !== $parsed) {
            throw new LogicException('Parsed links did not survive a round trip through the writer.');
        }

        if (array_map(Normal::of(...), Parser::parse($input, $base, false)) !== $parsed) {
            throw new LogicException('The regular-expression fast path and the scanner disagree.');
        }
    }

    if (crc32($input) % 16 === 0) {
        Links::from(str_repeat($input . ', ', intdiv(65_536, \strlen($input) + 2) + 1));
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(4096);
