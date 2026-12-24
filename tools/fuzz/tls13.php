<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\Internal\Tls13\Epoch;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\KeyShare;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Tools\Fuzz\MutatorWarnings;
use PsrComponents\Tools\Fuzz\Tls13Client;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();
    static $secp256r1 = KeyShare::generate(NamedGroup::Secp256r1);

    $client = static function () use ($secp256r1): ClientHandshake {
        $client = Tls13Client::create($secp256r1);
        $client->start();

        return $client;
    };

    $run = static function (array $pieces) use ($client): array {
        $handshake = $client();
        $events = [];

        try {
            foreach ($pieces as [$epoch, $bytes]) {
                $events = [...$events, ...$handshake->receive($epoch, $bytes)];
            }
        } catch (HandshakeFailure $failure) {
            if ($failure->getPrevious() instanceof Throwable) {
                throw $failure->getPrevious();
            }

            return ['failed', $failure->alert];
        }

        return ['received', serialize($events)];
    };

    $epochs = [Epoch::Initial, Epoch::Handshake, Epoch::Application];
    $selector = ord($input[0] ?? "\0");
    $payload = substr($input, 1);
    $messages = [];
    $offset = 0;

    while (strlen($payload) - $offset >= 4) {
        $length = unpack('N', "\0" . substr($payload, $offset + 1, 3));
        $end = min(strlen($payload), $offset + 4 + (int) ($length[1] ?? 0));
        $messages[] = substr($payload, $offset, $end - $offset);
        $offset = $end;
    }

    if ($offset < strlen($payload)) {
        $messages[] = substr($payload, $offset);
    }

    $whole = [];
    $pieces = [];
    $size = 1 + $selector % 13;

    foreach ($messages as $index => $message) {
        $epoch = $index < 5 ? $epochs[intdiv($selector, 3 ** $index) % 3] : Epoch::Application;
        $whole[] = [$epoch, $message];

        foreach (str_split($message, $size) as $piece) {
            $pieces[] = [$epoch, $piece];
        }
    }

    if ($run($pieces) !== $run($whole)) {
        throw new LogicException('Feeding the handshake bytes in pieces produced different events from feeding them one message at a time.');
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(8192);
