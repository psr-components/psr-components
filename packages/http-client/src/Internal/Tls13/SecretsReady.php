<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final readonly class SecretsReady
{
    public function __construct(public Epoch $epoch, public CipherSuite $suite, public string $client, public string $server) {}
}
