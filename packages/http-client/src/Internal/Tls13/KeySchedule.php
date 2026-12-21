<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use LogicException;

/**
 * @internal
 */
final class KeySchedule
{
    private ?string $handshakeSecret = null;

    public function __construct(private readonly CipherSuite $suite) {}

    /**
     * @return array{string, string}
     */
    public function handshakeSecrets(string $sharedSecret, string $helloHash): array
    {
        if ($this->handshakeSecret !== null) {
            throw new LogicException('Derive the handshake secrets once per key schedule.');
        }

        $hash = $this->suite->hash();
        $zeros = pack('x' . $this->suite->hashLength());
        $early = Hkdf::extract($hash, $zeros, $zeros);
        $derived = Hkdf::deriveSecret($hash, $early, 'derived', hash($hash, '', true));
        $this->handshakeSecret = Hkdf::extract($hash, $derived, $sharedSecret);

        return [
            Hkdf::deriveSecret($hash, $this->handshakeSecret, 'c hs traffic', $helloHash),
            Hkdf::deriveSecret($hash, $this->handshakeSecret, 's hs traffic', $helloHash),
        ];
    }

    /**
     * @return array{string, string}
     */
    public function applicationSecrets(string $serverFinishedHash): array
    {
        if ($this->handshakeSecret === null) {
            throw new LogicException('Derive the handshake secrets before the application secrets.');
        }

        $hash = $this->suite->hash();
        $derived = Hkdf::deriveSecret($hash, $this->handshakeSecret, 'derived', hash($hash, '', true));
        $master = Hkdf::extract($hash, $derived, pack('x' . $this->suite->hashLength()));

        return [
            Hkdf::deriveSecret($hash, $master, 'c ap traffic', $serverFinishedHash),
            Hkdf::deriveSecret($hash, $master, 's ap traffic', $serverFinishedHash),
        ];
    }

    public function finished(string $trafficSecret, string $transcriptHash): string
    {
        $hash = $this->suite->hash();
        $key = Hkdf::expandLabel($hash, $trafficSecret, 'finished', '', $this->suite->hashLength());

        return hash_hmac($hash, $transcriptHash, $key, true);
    }
}
