<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    try {
        $parsed = TransportParameters::parseFromServer($input);
    } catch (ProtocolError $error) {
        if ($error->getCode() !== TransportError::TransportParameterError->value) {
            throw new LogicException('Malformed transport parameters must fail with TRANSPORT_PARAMETER_ERROR (0x08), not ' . $error->getCode() . '.');
        }

        return;
    }

    $reparsed = TransportParameters::parseFromServer($parsed->encode());

    if (serialize($reparsed) !== serialize($parsed)) {
        throw new LogicException('Re-encoding parsed transport parameters and parsing them again must give an equal object.');
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(2048);
