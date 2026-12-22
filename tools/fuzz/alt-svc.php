<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\AltSvc\Alternative;
use PsrComponents\Http\Client\Internal\AltSvc\Header;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $parsed = Header::parse($input);

    if ($parsed === null) {
        return;
    }

    if ($parsed->clear !== ($parsed->alternatives === [])) {
        throw new LogicException('An advertisement is clear exactly when it holds no alternatives.');
    }

    if (\count($parsed->alternatives) > Header::MAX_ALTERNATIVES) {
        throw new LogicException('More alternatives than the parser considers.');
    }

    foreach ($parsed->alternatives as $alternative) {
        if ($alternative->port < 1 || $alternative->port > 65_535 || $alternative->maxAge < 0 || $alternative->maxAge > Header::MAX_AGE || $alternative->protocol === '') {
            throw new LogicException('An alternative is out of range.');
        }
    }

    $written = $parsed->clear ? 'clear' : implode(', ', array_map(
        static fn(Alternative $alternative): string => sprintf(
            '%s="%s:%d"; ma=%d',
            rawurlencode($alternative->protocol),
            str_contains($alternative->host, ':') ? '[' . $alternative->host . ']' : $alternative->host,
            $alternative->port,
            $alternative->maxAge,
        ),
        $parsed->alternatives,
    ));

    if (\strlen($written) <= Header::MAX_LENGTH && Header::parse($written) != $parsed) {
        throw new LogicException('A parsed Alt-Svc value did not survive a round trip through its serialisation.');
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(4096);
