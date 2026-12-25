<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Closure;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\Internal\Tls13\Completed;
use PsrComponents\Http\Client\Internal\Tls13\Encoder;
use PsrComponents\Http\Client\Internal\Tls13\Epoch;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeType;
use PsrComponents\Http\Client\Internal\Tls13\Hkdf;
use PsrComponents\Http\Client\Internal\Tls13\KeySchedule;
use PsrComponents\Http\Client\Internal\Tls13\KeyShare;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Internal\Tls13\Reader;
use PsrComponents\Http\Client\Internal\Tls13\SecretsReady;
use PsrComponents\Http\Client\Internal\Tls13\Send;
use PsrComponents\Http\Client\Tls;
use RuntimeException;

final class Tls13Server
{
    public const string CLIENT_PARAMETERS = 'client transport parameters';

    public const string SERVER_PARAMETERS = 'server transport parameters';

    public const array CIPHERS = ['aes-128-gcm', 'aes-128-ecb', 'aes-256-gcm', 'aes-256-ecb', 'chacha20-poly1305', 'chacha20'];

    public const string SIGNATURE_ALGORITHMS = "\x00\x0d\x00\x04\x00\x02\x04\x03";

    private const string RETRY_RANDOM = "\xcf\x21\xad\x74\xe5\x9a\x61\x11\xbe\x1d\x8c\x02\x1e\x65\xb8\x91\xc2\xa2\x11\x16\x7a\xbb\x8c\x5e\x07\x9e\x09\xe2\xc8\xa8\x33\x9c";

    /** @var array{string, string}|null */
    public ?array $handshakeSecrets = null;

    /** @var array{string, string}|null */
    public ?array $applicationSecrets = null;

    public string $clientRandom = '';

    /** @var list<int> */
    public array $offeredSuites = [];

    private string $transcript = '';

    private ?KeySchedule $schedule = null;

    /** @var array<string, string> */
    private static array $pem = [];

    public function __construct(
        public CipherSuite $suite = CipherSuite::Aes128GcmSha256,
        public ?string $alpn = 'h3',
        public ?string $transportParameters = self::SERVER_PARAMETERS,
        public ?string $certificateRequest = null,
        public string $certificateRequestExtensions = self::SIGNATURE_ALGORITHMS,
        public bool $echoServerName = false,
        public bool $trusted = true,
        public bool $forgeSignature = false,
        public bool $forgeFinished = false,
        public bool $ipAddress = false,
        public ?int $retryCookie = null,
    ) {}

    /**
     * @param list<string> $ciphers
     * @param (Closure(NamedGroup): KeyShare)|null $keyShare
     * @param (Closure(int): string)|null $random
     * @param list<string> $alpn
     * @param list<CipherSuite>|null $suites
     * @param (Closure(string): void)|null $keyLog
     */
    public static function client(string $host = 'localhost', array $ciphers = self::CIPHERS, bool $x25519 = true, bool $secp256r1 = true, ?Closure $keyShare = null, ?Closure $random = null, array $alpn = ['h3'], ?array $suites = null, ?Closure $keyLog = null): ClientHandshake
    {
        return new ClientHandshake($host, $alpn, self::CLIENT_PARAMETERS, new CertificateValidator(new Tls(caFile: Certificates::authority()['caFile'])), new Capabilities($ciphers, $x25519, $secp256r1, true, true), $keyShare, $random, $suites, $keyLog);
    }

    /** @return array{random: string, suites: list<int>, groups: list<int>, shares: array<int, string>, extensions: array<int, string>} */
    public static function clientHello(string $message): array
    {
        $reader = new Reader(substr($message, 4));
        $reader->bytes(2);
        $random = $reader->bytes(32);
        $reader->vector8();
        $suites = self::codes($reader->vector16());
        $reader->vector8();
        $extensions = $reader->extensions();
        $reader->end();
        $entries = new Reader(new Reader($extensions[0x33] ?? '')->vector16());
        $shares = [];

        while (!$entries->done()) {
            $shares[$entries->u16()] = $entries->vector16();
        }

        return ['random' => $random, 'suites' => $suites, 'groups' => self::codes(new Reader($extensions[0x0a] ?? '')->vector16()), 'shares' => $shares, 'extensions' => $extensions];
    }

    public static function message(HandshakeType $type, string $body): string
    {
        return Encoder::message($type, $body);
    }

    public static function vector(int $width, string $bytes): string
    {
        return Encoder::vector($width, $bytes);
    }

    public static function ticket(string $ticket = 'ticket'): string
    {
        return self::message(HandshakeType::NewSessionTicket, pack('N', 7200) . pack('N', 0x01020304) . self::vector(1, 'nonce') . self::vector(2, $ticket) . self::vector(2, self::extension(0x2a, pack('N', 0xffffffff))));
    }

    /** @return list<Completed|SecretsReady|Send> */
    public function handshake(ClientHandshake $client): array
    {
        return [...$client->receive(Epoch::Initial, $this->serverHello($client->start())), ...$client->receive(Epoch::Handshake, $this->flight())];
    }

    public function helloRetryRequest(string $clientHello, ?NamedGroup $group, ?string $cookie = null): string
    {
        $extensions = self::extension(0x2b, "\x03\x04")
            . ($group === null ? '' : self::extension(0x33, pack('n', $group->value)))
            . ($cookie === null ? '' : self::extension(0x2c, self::vector(2, $cookie)));
        $retry = self::message(HandshakeType::ServerHello, $this->helloBody(self::RETRY_RANDOM, $extensions));
        $this->transcript = self::message(HandshakeType::MessageHash, hash($this->suite->hash(), $this->transcript . $clientHello, true)) . $retry;

        return $retry;
    }

    public function serverHello(string $clientHello, ?NamedGroup $group = null): string
    {
        $offered = self::clientHello($clientHello);
        $this->clientRandom = $offered['random'];
        $this->offeredSuites = $offered['suites'];
        $shares = $offered['shares'];
        $group ??= array_find(array_map(NamedGroup::tryFrom(...), array_keys($shares)), static fn(?NamedGroup $known): bool => $known !== null) ?? NamedGroup::from((int) array_key_first($shares));
        $share = KeyShare::generate($group);
        $hello = self::message(HandshakeType::ServerHello, $this->helloBody(random_bytes(32), self::extension(0x2b, "\x03\x04") . self::extension(0x33, pack('n', $group->value) . self::vector(2, $share->public))));
        $this->transcript .= $clientHello . $hello;

        if (isset($shares[$group->value])) {
            $this->schedule = new KeySchedule($this->suite);
            $this->handshakeSecrets = $this->schedule->handshakeSecrets($share->agree($shares[$group->value]), $this->hash());
        }

        return $hello;
    }

    public function flight(): string
    {
        $files = Certificates::authority();
        [$certificateFile, $keyFile] = match (true) {
            !$this->trusted => [$files['defaultCertFile'], $files['defaultKeyFile']],
            $this->ipAddress => [$files['ipCertFile'], $files['ipKeyFile']],
            default => [$files['certFile'], $files['keyFile']],
        };
        $certificate = openssl_x509_read(self::$pem[$certificateFile] ??= (string) file_get_contents($certificateFile));
        $key = openssl_pkey_get_private(self::$pem[$keyFile] ??= (string) file_get_contents($keyFile));

        if ($certificate === false || $key === false || $this->schedule === null || $this->handshakeSecrets === null) {
            throw new RuntimeException('The test server needs its certificate and a ServerHello that shares a key before it sends its flight.');
        }

        $extensions = ($this->echoServerName ? self::extension(0x00, '') : '')
            . ($this->alpn === null ? '' : self::extension(0x10, self::vector(2, self::vector(1, $this->alpn))))
            . ($this->transportParameters === null ? '' : self::extension(0x39, $this->transportParameters));
        $flight = self::message(HandshakeType::EncryptedExtensions, self::vector(2, $extensions));

        if ($this->certificateRequest !== null) {
            $flight .= self::message(HandshakeType::CertificateRequest, self::vector(1, $this->certificateRequest) . self::vector(2, $this->certificateRequestExtensions));
        }

        $flight .= self::message(HandshakeType::Certificate, self::vector(1, '') . self::vector(3, self::vector(3, Certificates::der($certificate)) . self::vector(2, '')));
        $this->transcript .= $flight;
        $context = $this->forgeSignature ? "TLS 1.3, client CertificateVerify\x00" : "TLS 1.3, server CertificateVerify\x00";

        if (!openssl_sign(str_repeat("\x20", 64) . $context . $this->hash(), $signature, $key, OPENSSL_ALGO_SHA256) || !\is_string($signature)) {
            throw new RuntimeException('The test server could not sign its CertificateVerify: ' . openssl_error_string());
        }

        $verify = self::message(HandshakeType::CertificateVerify, pack('n', 0x0403) . self::vector(2, $signature));
        $this->transcript .= $verify;
        $verifyData = $this->verifyData($this->handshakeSecrets[1], $this->hash());
        $finished = self::message(HandshakeType::Finished, $this->forgeFinished ? substr_replace($verifyData, \chr(\ord($verifyData[0]) ^ 1), 0, 1) : $verifyData);
        $this->transcript .= $finished;
        $this->applicationSecrets = $this->schedule->applicationSecrets($this->hash());

        return $flight . $verify . $finished;
    }

    /** @return array{hello: string, flight: string, handshake: array{string, string}, application: array{string, string}} */
    public function respond(string $clientHello): array
    {
        $hello = $this->serverHello($clientHello);
        $flight = $this->flight();

        if ($this->handshakeSecrets === null || $this->applicationSecrets === null) {
            throw new RuntimeException('The test server derived no secrets; the ClientHello offered no key share it can use.');
        }

        return ['hello' => $hello, 'flight' => $flight, 'handshake' => $this->handshakeSecrets, 'application' => $this->applicationSecrets];
    }

    public function verifyClientFinished(string $bytes): bool
    {
        return hash_equals($this->clientFlight(), $bytes);
    }

    public function clientFlight(): string
    {
        $certificate = $this->certificateRequest === null ? '' : self::message(HandshakeType::Certificate, self::vector(1, $this->certificateRequest) . self::vector(3, ''));

        return $certificate . self::message(HandshakeType::Finished, $this->verifyData($this->handshakeSecrets[0] ?? '', hash($this->suite->hash(), $this->transcript . $certificate, true)));
    }

    public static function extension(int $type, string $data): string
    {
        return Encoder::extension($type, $data);
    }

    /** @return list<int> */
    private static function codes(string $bytes): array
    {
        /** @var list<int> */
        return array_values(unpack('n*', $bytes) ?: []);
    }

    private function helloBody(string $random, string $extensions): string
    {
        return pack('n', 0x0303) . $random . self::vector(1, '') . pack('n', $this->suite->value) . "\x00" . self::vector(2, $extensions);
    }

    private function verifyData(string $secret, string $transcriptHash): string
    {
        $hash = $this->suite->hash();

        return hash_hmac($hash, $transcriptHash, Hkdf::expandLabel($hash, $secret, 'finished', '', $this->suite->hashLength()), true);
    }

    private function hash(): string
    {
        return hash($this->suite->hash(), $this->transcript, true);
    }
}
