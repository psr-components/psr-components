<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use Closure;
use LogicException;
use Throwable;

/**
 * @internal
 */
final class ClientHandshake
{
    /** @var list<CipherSuite> */
    private readonly array $suites;

    /** @var list<NamedGroup> */
    private readonly array $groups;

    /** @var list<SignatureScheme> */
    private readonly array $schemes;

    /** @var Closure(NamedGroup): KeyShare */
    private readonly Closure $keyShare;

    private readonly string $random;

    private readonly string $sni;

    private KeyShare $share;

    private CipherSuite $suite;

    private KeySchedule $schedule;

    private ?CipherSuite $retrySuite = null;

    private Epoch $epoch = Epoch::Initial;

    /** @var list<HandshakeType> */
    private array $expected = [];

    /** @var array<string, string> */
    private array $buffers = [];

    private string $transcript = '';

    private string $clientSecret = '';

    private string $serverSecret = '';

    private string $leaf = '';

    private bool $certificateRequested = false;

    private string $protocol = '';

    private string $peerParameters = '';

    private ?HandshakeFailure $failure = null;

    /**
     * @param list<string> $alpn
     * @param (Closure(NamedGroup): KeyShare)|null $keyShare
     * @param (Closure(int): string)|null $random
     * @param list<CipherSuite>|null $suites
     * @param (Closure(string): void)|null $keyLog
     */
    public function __construct(
        private readonly string $serverName,
        private readonly array $alpn,
        private readonly string $transportParameters,
        private readonly CertificateValidator $validator,
        Capabilities $capabilities,
        ?Closure $keyShare = null,
        ?Closure $random = null,
        ?array $suites = null,
        private readonly ?Closure $keyLog = null,
    ) {
        if ($alpn === []) {
            throw new LogicException('Offer at least one application protocol.');
        }

        $available = $capabilities->suites();
        $offered = [];

        foreach ($suites ?? $available as $suite) {
            if (\in_array($suite, $available, true) && !\in_array($suite, $offered, true)) {
                $offered[] = $suite;
            }
        }

        $this->suites = $offered;

        if ($suites !== null && $this->suites === []) {
            throw new LogicException(\sprintf('None of the requested cipher suites (%s) is available in this PHP; Capabilities::missing() names what it lacks.', implode(', ', array_map(static fn(CipherSuite $suite): string => $suite->name, $suites))));
        }

        $this->groups = $capabilities->groups();
        $this->schemes = $capabilities->schemes();
        $this->suite = $this->suites[0] ?? throw new LogicException('This PHP has no TLS 1.3 cipher suite to offer; Capabilities::missing() names what it lacks.');
        $group = \in_array(NamedGroup::X25519, $this->groups, true) ? NamedGroup::X25519 : ($this->groups[0] ?? throw new LogicException('This PHP has no TLS 1.3 key exchange group to offer; Capabilities::missing() names what it lacks.'));
        $this->keyShare = $keyShare ?? KeyShare::generate(...);
        $this->share = ($this->keyShare)($group);
        $this->random = ($random ?? random_bytes(...))(32);
        $this->schedule = new KeySchedule($this->suite);
        $this->sni = strtolower(str_ends_with($serverName, '.') ? substr($serverName, 0, -1) : $serverName);
    }

    public function start(): string
    {
        if ($this->failure instanceof HandshakeFailure) {
            throw $this->failure;
        }

        if ($this->transcript !== '') {
            throw new LogicException('The handshake has already started.');
        }

        $this->expected = [HandshakeType::ServerHello];

        return $this->hello(null);
    }

    /** @return list<Completed|SecretsReady|Send> */
    public function receive(Epoch $epoch, string $bytes): array
    {
        if ($this->failure instanceof HandshakeFailure) {
            throw $this->failure;
        }

        try {
            return $this->consume($epoch, $bytes);
        } catch (HandshakeFailure $failure) {
            throw $this->failure = $failure;
        } catch (Throwable $error) {
            throw $this->failure = new HandshakeFailure(Alert::InternalError, \sprintf("the TLS handshake stopped on an error of this client's own (%s: %s). This is a defect in psr-components/http-client; please report it", $error::class, $error->getMessage()), $error);
        }
    }

    /** @return list<Completed|SecretsReady|Send> */
    private function consume(Epoch $epoch, string $bytes): array
    {
        if ($bytes !== '' && self::level($epoch) < self::level($this->epoch)) {
            throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent bytes at the %s level after the handshake moved to the %s level', $epoch->name, $this->epoch->name));
        }

        $buffer = ($this->buffers[$epoch->name] ?? '') . $bytes;
        $messages = Messages::split($buffer);
        $this->buffers[$epoch->name] = $buffer;
        $events = [];

        foreach ($messages as [$type, $body]) {
            $events = [...$events, ...$this->handle($epoch, $type, $body)];
        }

        if ($buffer !== '' && self::level($epoch) < self::level($this->epoch)) {
            throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server left %d %s unread at the %s level after the handshake moved to the %s level', \strlen($buffer), \strlen($buffer) === 1 ? 'byte' : 'bytes', $epoch->name, $this->epoch->name));
        }

        return $events;
    }

    private static function level(Epoch $epoch): int
    {
        return match ($epoch) {
            Epoch::Initial => 0,
            Epoch::Handshake => 1,
            Epoch::Application => 2,
        };
    }

    /** @return list<Completed|SecretsReady|Send> */
    private function handle(Epoch $epoch, HandshakeType $type, string $body): array
    {
        if ($epoch !== $this->epoch || !\in_array($type, $this->expected, true)) {
            $expected = $this->expected === [] ? 'nothing' : implode(' or ', array_map(static fn(HandshakeType $type): string => $type->name, $this->expected));

            throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent %s at the %s level, where the client expects %s at the %s level', $type->name, $epoch->name, $expected, $this->epoch->name));
        }

        $message = Encoder::message($type, $body);

        return match ($type) {
            HandshakeType::ServerHello => $this->serverHello($body, $message),
            HandshakeType::EncryptedExtensions => $this->encryptedExtensions($body, $message),
            HandshakeType::CertificateRequest => $this->certificateRequest($body, $message),
            HandshakeType::Certificate => $this->certificate($body, $message),
            HandshakeType::CertificateVerify => $this->certificateVerify($body, $message),
            HandshakeType::Finished => $this->finished($body, $message),
            default => self::ticket($body),
        };
    }

    /** @return list<SecretsReady|Send> */
    private function serverHello(string $body, string $message): array
    {
        $hello = ServerHello::parse($body, $this->suites);

        if ($hello->retry) {
            return $this->retry($hello, $message);
        }

        if ($this->retrySuite instanceof CipherSuite && $hello->suite !== $this->retrySuite) {
            throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server chose %s in its ServerHello after choosing %s in its HelloRetryRequest', $hello->suite->name, $this->retrySuite->name));
        }

        [$group, $public] = $hello->share ?? [null, ''];

        if ($group !== $this->share->group) {
            throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server answered with a key share for %s, but the client sent one only for %s', $group->name ?? 'no group', $this->share->group->name));
        }

        $this->suite = $hello->suite;
        $this->schedule = new KeySchedule($hello->suite);
        $this->transcript .= $message;
        [$this->clientSecret, $this->serverSecret] = $this->schedule->handshakeSecrets($this->share->agree($public), $this->hash());
        $this->epoch = Epoch::Handshake;
        $this->expected = [HandshakeType::EncryptedExtensions];

        $this->log('CLIENT_HANDSHAKE_TRAFFIC_SECRET', $this->clientSecret);
        $this->log('SERVER_HANDSHAKE_TRAFFIC_SECRET', $this->serverSecret);

        return [new SecretsReady(Epoch::Handshake, $hello->suite, $this->clientSecret, $this->serverSecret)];
    }

    /** @return list<Send> */
    private function retry(ServerHello $retry, string $message): array
    {
        if ($this->retrySuite instanceof CipherSuite) {
            throw new HandshakeFailure(Alert::UnexpectedMessage, 'the server sent a second HelloRetryRequest; TLS 1.3 allows one per handshake');
        }

        $group = $retry->selectedGroup;

        if ($group === $this->share->group) {
            throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client already sent one', $group->name));
        }

        if ($group instanceof NamedGroup && !\in_array($group, $this->groups, true)) {
            throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client did not offer that group', $group->name));
        }

        $this->retrySuite = $retry->suite;
        $this->transcript = Encoder::message(HandshakeType::MessageHash, hash($retry->suite->hash(), $this->transcript, true)) . $message;

        if ($group instanceof NamedGroup) {
            $this->share = ($this->keyShare)($group);
        }

        $extensions = \strlen(ClientHello::extensions($this->sni, $this->groups, [[$this->share->group, $this->share->public]], $this->schemes, $this->alpn, $this->transportParameters, $retry->cookie));

        if ($extensions > 0xFFFF) {
            throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server sent a %d-byte cookie in its HelloRetryRequest; the ClientHello that returns it would carry %d bytes of extensions, and TLS allows 65535', \strlen($retry->cookie ?? ''), $extensions));
        }

        return [new Send(Epoch::Initial, $this->hello($retry->cookie))];
    }

    /** @return list<never> */
    private function encryptedExtensions(string $body, string $message): array
    {
        $extensions = EncryptedExtensions::parse($body, $this->alpn, ClientHello::namesServer($this->sni));
        $this->protocol = $extensions->alpn;
        $this->peerParameters = $extensions->transportParameters;
        $this->transcript .= $message;
        $this->expected = [HandshakeType::CertificateRequest, HandshakeType::Certificate];

        return [];
    }

    /** @return list<never> */
    private function certificateRequest(string $body, string $message): array
    {
        CertificateRequest::parse($body);
        $this->certificateRequested = true;
        $this->transcript .= $message;
        $this->expected = [HandshakeType::Certificate];

        return [];
    }

    /** @return list<never> */
    private function certificate(string $body, string $message): array
    {
        $chain = Certificate::parse($body);
        $this->validator->validate($chain, $this->serverName);
        $this->leaf = $chain[0];
        $this->transcript .= $message;
        $this->expected = [HandshakeType::CertificateVerify];

        return [];
    }

    /** @return list<never> */
    private function certificateVerify(string $body, string $message): array
    {
        [$scheme, $signature] = CertificateVerify::parse($body, $this->schemes);
        SignatureVerifier::verify($scheme, $this->leaf, $this->hash(), $signature);
        $this->transcript .= $message;
        $this->expected = [HandshakeType::Finished];

        return [];
    }

    /** @return list<Completed|SecretsReady|Send> */
    private function finished(string $body, string $message): array
    {
        if (!hash_equals($this->schedule->finished($this->serverSecret, $this->hash()), $body)) {
            throw new HandshakeFailure(Alert::DecryptError, 'the server Finished message does not match the handshake transcript');
        }

        $this->transcript .= $message;
        [$client, $server] = $this->schedule->applicationSecrets($this->hash());
        $flight = $this->certificateRequested ? Encoder::message(HandshakeType::Certificate, Encoder::vector(1, '') . Encoder::vector(3, '')) : '';
        $this->transcript .= $flight;
        $flight .= Encoder::message(HandshakeType::Finished, $this->schedule->finished($this->clientSecret, $this->hash()));
        $this->epoch = Epoch::Application;
        $this->expected = [HandshakeType::NewSessionTicket];

        $this->log('CLIENT_TRAFFIC_SECRET_0', $client);
        $this->log('SERVER_TRAFFIC_SECRET_0', $server);

        return [
            new SecretsReady(Epoch::Application, $this->suite, $client, $server),
            new Send(Epoch::Handshake, $flight),
            new Completed($this->protocol, $this->peerParameters),
        ];
    }

    /** @return list<never> */
    private static function ticket(string $body): array
    {
        $reader = new Reader($body);
        $reader->bytes(8);
        $reader->vector8();

        if ($reader->vector16() === '') {
            throw new HandshakeFailure(Alert::DecodeError, 'the server sent a NewSessionTicket with an empty ticket');
        }

        $reader->extensions();
        $reader->end();

        return [];
    }

    private function hello(?string $cookie): string
    {
        $hello = ClientHello::encode($this->random, $this->sni, $this->suites, $this->groups, [[$this->share->group, $this->share->public]], $this->schemes, $this->alpn, $this->transportParameters, $cookie);
        $this->transcript .= $hello;

        return $hello;
    }

    private function hash(): string
    {
        return hash($this->suite->hash(), $this->transcript, true);
    }

    private function log(string $label, string $secret): void
    {
        if ($this->keyLog instanceof Closure) {
            ($this->keyLog)($label . ' ' . bin2hex($this->random) . ' ' . bin2hex($secret) . "\n");
        }
    }
}
