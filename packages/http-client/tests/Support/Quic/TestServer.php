<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Closure;
use PsrComponents\Http\Client\Internal\Quic\Php\AckTracker;
use PsrComponents\Http\Client\Internal\Quic\Php\Core;
use PsrComponents\Http\Client\Internal\Quic\Php\FlowCredit;
use PsrComponents\Http\Client\Internal\Quic\Php\FrameCodec;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\InitialSecrets;
use PsrComponents\Http\Client\Internal\Quic\Php\Keys;
use PsrComponents\Http\Client\Internal\Quic\Php\Packet;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\Reassembly;
use PsrComponents\Http\Client\Internal\Quic\Php\RetryIntegrity;
use PsrComponents\Http\Client\Internal\Quic\Php\SendStream;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tls;
use RuntimeException;

final class TestServer
{
    public const string CLIENT_DCID = "\x83\x94\xc8\xf0\x3e\x51\x57\x08";

    public const string CLIENT_SCID = 'client01';

    public const string SCID = 'server01';

    public const string RETRY_SCID = 'retry001';

    public const string SECOND_RETRY_SCID = 'retry002';

    public const string FOREIGN_DCID = 'foreign1';

    public const string TOKEN = 'retry token';

    public const string RESET_TOKEN = 'reset token 0123';

    private const int RETRANSMIT_NS = 100_000_000;

    private const array SPACES = ['Initial', 'Handshake', 'Application'];

    private const int STREAM_PAYLOAD = 1_100;

    private const int STREAM_FRAME_OVERHEAD = 20;

    private const int PACKET_THRESHOLD = 3;

    public int $retransmissions = 0;

    public int $duplicateCrypto = 0;

    public bool $complete = false;

    public bool $handshakeDoneAcked = false;

    public int $oneRttReceived = 0;

    public ?ConnectionClose $close = null;

    public ?string $closeSpace = null;

    public ?ServerStreams $app = null;

    /** @var (Closure(list<object>): bool)|null */
    public ?Closure $drop = null;

    public int $dropped = 0;

    public bool $silent = false;

    public bool $forgotten = false;

    private ?int $forgetAfter = null;

    private ?int $silenceAfter = null;

    public bool $confirm = true;

    public bool $discardHandshake = false;

    public bool $dropsRestOfDatagram = false;

    /** @var array<int, int> */
    public array $ackLatency = [];

    /** @var list<string> */
    public array $applicationDcids = [];

    /** @var array<int, int> */
    public array $sentAt = [];

    /** @var list<string> */
    public array $initialDcids = [];

    /** @var list<list<string>> */
    public array $datagramTypes = [];

    /** @var array<string, list<int>> */
    public array $acked = ['Initial' => [], 'Handshake' => [], 'Application' => []];

    private ?string $originalDcid = null;

    private string $clientScid = self::CLIENT_SCID;

    private ?string $retrySource = null;

    private bool $versionsSent = false;

    private bool $bogusRetrySent = false;

    private bool $responded = false;

    private bool $extrasQueued = false;

    private bool $latePingSent = false;

    private bool $handshakeDonePending = false;

    /** @var array<string, ?Keys> */
    private array $read = ['Initial' => null, 'Handshake' => null, 'Application' => null];

    /** @var array<string, ?Keys> */
    private array $write = ['Initial' => null, 'Handshake' => null, 'Application' => null];

    /** @var array<string, int> */
    private array $next = ['Initial' => 0, 'Handshake' => 0, 'Application' => 0];

    /** @var array<string, int> */
    private array $largest = ['Initial' => -1, 'Handshake' => -1, 'Application' => -1];

    /** @var array<string, int> */
    private array $peerAcked = ['Initial' => -1, 'Handshake' => -1, 'Application' => -1];

    /** @var array<string, AckTracker> */
    private array $acks = [];

    /** @var array<string, Reassembly> */
    private array $in = [];

    /** @var array<string, string> */
    private array $received = ['Initial' => '', 'Handshake' => '', 'Application' => ''];

    /** @var array<string, int> */
    private array $receivedEnd = ['Initial' => 0, 'Handshake' => 0, 'Application' => 0];

    /** @var array<string, SendStream> */
    private array $out = [];

    /** @var array<string, int> */
    private array $chunk = ['Initial' => 1_000, 'Handshake' => 1_000, 'Application' => 1_000];

    /** @var array<string, list<object>> */
    private array $control = ['Initial' => [], 'Handshake' => [], 'Application' => []];

    /** @var array<string, array<int, list<object>>> */
    private array $unacked = ['Initial' => [], 'Handshake' => [], 'Application' => []];

    /** @var list<string> */
    private array $queue = [];

    private ?int $retransmitAt = null;

    private int $backoff = 0;

    private ?KeyPhases $keys = null;

    /**
     * @param list<int>|null $versions
     * @param (Closure(TransportParameters): TransportParameters)|null $parameters
     * @param array<string, list<object>> $extras
     */
    public function __construct(
        public readonly Tls13Server $tls = new Tls13Server(),
        private readonly ?string $retry = null,
        private readonly ?array $versions = null,
        private readonly bool $versionsLate = false,
        private readonly ?Closure $parameters = null,
        private readonly int $datagramSize = 1_200,
        private readonly bool $handshakeFirst = false,
        private readonly int $handshakePackets = 0,
        private readonly bool $halfRtt = false,
        private readonly string $initialToken = '',
        private readonly ?string $foreign = null,
        private readonly bool $reverse = false,
        private readonly bool $lateInitialPing = false,
        private readonly array $extras = [],
        private readonly bool $echo = true,
        private readonly int $streamPayload = self::STREAM_PAYLOAD,
    ) {
        foreach (self::SPACES as $space) {
            $this->acks[$space] = new AckTracker();
            $this->in[$space] = new Reassembly(1 << 20, TransportError::CryptoBufferExceeded);
            $this->out[$space] = new SendStream(0, VarInt::MAX, new FlowCredit(VarInt::MAX));
        }
    }

    /** @param list<string> $alpn */
    public static function core(array $alpn = ['h3'], string $host = 'localhost', ?TransportParameters $local = null, ?int $keyUpdateAfter = null, ?Closure $applicationError = null, ?Tls $trust = null, ?int $integrityLimit = null, ?Closure $keyLog = null): Core
    {
        $local ??= TransportParameters::client(self::CLIENT_SCID);
        $tls = new ClientHandshake($host, $alpn, $local->encode(), new CertificateValidator($trust ?? new Tls(caFile: Certificates::authority()['caFile'])), new Capabilities(Tls13Server::CIPHERS, true, true, true, true), keyLog: $keyLog);

        return new Core($tls, $local, self::CLIENT_DCID, self::CLIENT_SCID, $keyUpdateAfter, $applicationError, integrityLimit: $integrityLimit);
    }

    public static function statelessReset(string $token = self::RESET_TOKEN, int $length = 43): string
    {
        return "\x5b" . str_repeat("\xa7", $length - 1 - \strlen($token)) . $token;
    }

    /**
     * @param class-string $class
     *
     * @return Closure(list<object>): bool
     */
    public static function dropFirst(string $class): Closure
    {
        $dropped = false;

        return static function (array $frames) use ($class, &$dropped): bool {
            if ($dropped || !array_any($frames, static fn(object $frame): bool => $frame instanceof $class)) {
                return false;
            }

            return $dropped = true;
        };
    }

    /** @param array<string, mixed> $overrides */
    public static function with(TransportParameters $parameters, array $overrides): TransportParameters
    {
        return new TransportParameters(...[...get_object_vars($parameters), ...$overrides]);
    }

    public function send(string $space, object $frame, int $now): void
    {
        $this->control[$space][] = $frame;
        $this->flush($now);
    }

    public function receive(string $datagram, int $now): void
    {
        if ($this->forgotten) {
            $this->queue[] = self::statelessReset();

            return;
        }

        if ($this->close !== null || $this->silent) {
            return;
        }

        foreach (Packets::split($datagram, \strlen(self::SCID)) as $packet) {
            if (!$this->packet($packet, $now) && $this->dropsRestOfDatagram) {
                break;
            }
        }

        if ($this->close !== null) {
            return;
        }

        if ($this->forgetAfter !== null && !array_any(array_keys($this->unacked['Application']), fn(int $number): bool => $number <= $this->forgetAfter)) {
            $this->forget();

            return;
        }

        if ($this->silenceAfter !== null && !array_any(array_keys($this->unacked['Application']), fn(int $number): bool => $number <= $this->silenceAfter)) {
            $this->silent = true;

            return;
        }

        $this->app?->service();
        $this->flush($now);
    }

    public function openUnidirectional(string $payload, int $now, bool $fin = true): int
    {
        $id = $this->streams()->openUnidirectional($payload, $fin);
        $this->flush($now);

        return $id;
    }

    public function write(int $id, string $bytes, bool $fin, int $now): void
    {
        $this->streams()->write($id, $bytes, $fin);
        $this->flush($now);
    }

    public function resetStream(int $id, int $code, int $now): void
    {
        $this->streams()->reset($id, $code);
        $this->flush($now);
    }

    public function stopStream(int $id, int $code, int $now): void
    {
        $this->streams()->stop($id, $code);
        $this->flush($now);
    }

    public function read(bool $reading, int $now): void
    {
        $this->streams()->reading = $reading;
        $this->streams()->service();
        $this->flush($now);
    }

    public function keys(): KeyPhases
    {
        return $this->keys ?? throw new RuntimeException('The test server has no 1-RTT keys before it answers the ClientHello.');
    }

    public function updateKeys(): void
    {
        $this->keys()->update();
    }

    /** @param list<object> $frames */
    public function seal(array $frames): string
    {
        return Packets::seal(PacketType::OneRtt, $this->clientScid, self::SCID, '', $this->next['Application']++, $this->peerAcked['Application'], implode('', array_map(FrameCodec::encode(...), $frames)), $this->keys()->write, $this->keys()->phase);
    }

    public function forget(): void
    {
        $this->forgotten = true;
        $this->silent = true;
        $this->queue[] = self::statelessReset();
    }

    public function forgetOnceAcked(): void
    {
        $this->forgetAfter = max([-1, ...array_keys($this->unacked['Application'])]);
    }

    public function silenceOnceAcked(): void
    {
        $this->silenceAfter = max([-1, ...array_keys($this->unacked['Application'])]);
    }

    public function shutdown(ConnectionClose $frame, int $now): void
    {
        $this->send('Application', $frame, $now);
        $this->silent = true;
    }

    public function streams(): ServerStreams
    {
        return $this->app ?? throw new RuntimeException('The test server has no streams before it answers the ClientHello.');
    }

    public function transmit(int $now): ?string
    {
        return array_shift($this->queue);
    }

    public function timer(): ?int
    {
        return $this->close === null && !$this->silent ? $this->retransmitAt : null;
    }

    public function expire(int $now): void
    {
        if ($this->retransmitAt === null || $this->retransmitAt > $now || $this->close !== null || $this->silent) {
            return;
        }

        foreach (self::SPACES as $space) {
            foreach (array_keys($this->unacked[$space]) as $number) {
                $this->lose($space, $number);
            }
        }

        ++$this->retransmissions;
        ++$this->backoff;
        $this->retransmitAt = null;
        $this->flush($now);
    }

    private function packet(string $packet, int $now): bool
    {
        [$type, $dcid] = Packets::peek($packet, \strlen(self::SCID)) ?? [null, ''];
        $space = match ($type) {
            PacketType::Initial => 'Initial',
            PacketType::Handshake => 'Handshake',
            PacketType::OneRtt => 'Application',
            default => null,
        };

        if ($space === null) {
            return false;
        }

        $opened = $space === 'Initial' ? $this->initial($packet, $dcid) : $this->open($space, $packet);

        if ($opened === null) {
            return false;
        }

        if ($space === 'Handshake' && $this->read['Initial'] !== null && !$this->lateInitialPing) {
            $this->read['Initial'] = $this->write['Initial'] = null;
            $this->unacked['Initial'] = [];
        }

        if ($space === 'Handshake' && $this->lateInitialPing && !$this->latePingSent) {
            $this->latePingSent = true;
            $this->control['Initial'][] = new Ping();
        }

        if ($space === 'Application') {
            ++$this->oneRttReceived;
            $this->applicationDcids[] = $dcid;
        }

        $frames = FrameCodec::parse($opened->payload, $opened->type);

        if ($this->drop !== null && ($this->drop)($frames)) {
            ++$this->dropped;

            return true;
        }
        $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);

        if (!$this->acks[$space]->received($opened->packetNumber, $eliciting, $now)) {
            return true;
        }

        foreach ($frames as $frame) {
            if ($frame instanceof Ack) {
                $this->ack($space, $frame, $now);
            } elseif ($frame instanceof Crypto) {
                $this->crypto($space, $frame);
            } elseif ($frame instanceof ConnectionClose) {
                $this->close = $frame;
                $this->closeSpace = $space;
                $this->queue = [];
            } elseif ($space === 'Application') {
                $this->app?->frame($frame);
            }
        }

        return true;
    }

    private function initial(string $packet, string $dcid): ?Packet
    {
        $this->initialDcids[] = $dcid;

        if ($this->read['Initial'] !== null) {
            return $this->open('Initial', $packet);
        }

        if ($this->responded) {
            return null;
        }

        [$client, $server] = InitialSecrets::for($dcid);
        $opened = Packets::open($packet, $client, -1, \strlen(self::SCID));

        if ($opened === null) {
            return null;
        }

        $this->originalDcid ??= $dcid;
        $this->clientScid = $opened->scid;

        if ($this->versions !== null && !$this->versionsLate && !$this->versionsSent) {
            $this->versionsSent = true;
            $this->queue[] = $this->versionNegotiation($dcid);

            if (!\in_array(1, $this->versions, true)) {
                return null;
            }
        }

        if (($this->retry === 'valid' || $this->retry === 'twice') && $opened->token === '') {
            $this->queue[] = $this->retryPacket(self::RETRY_SCID, self::TOKEN);

            return null;
        }

        if ($this->retry === 'twice') {
            $this->queue[] = $this->retryPacket(self::SECOND_RETRY_SCID, 'second token');
        }

        if (\in_array($this->retry, ['bad tag', 'same scid', 'empty token'], true) && !$this->bogusRetrySent) {
            $this->bogusRetrySent = true;
            $this->queue[] = match ($this->retry) {
                'bad tag' => substr_replace($retry = $this->retryPacket(self::RETRY_SCID, self::TOKEN), \chr(\ord($retry[-1]) ^ 1), -1),
                'same scid' => $this->retryPacket($this->originalDcid, self::TOKEN),
                default => $this->retryPacket(self::RETRY_SCID, ''),
            };
        }

        $this->retrySource = $this->retry === 'valid' || $this->retry === 'twice' ? self::RETRY_SCID : null;
        $this->read['Initial'] = $client;
        $this->write['Initial'] = $server;
        $this->largest['Initial'] = $opened->packetNumber;

        return $opened;
    }

    private function open(string $space, string $packet): ?Packet
    {
        $keys = $this->read[$space];
        $opened = match (true) {
            $keys === null => null,
            $space === 'Application' => $this->keys()->open($packet, $this->largest[$space], \strlen(self::SCID)),
            default => Packets::open($packet, $keys, $this->largest[$space], \strlen(self::SCID)),
        };

        if ($opened !== null) {
            $this->largest[$space] = max($this->largest[$space], $opened->packetNumber);
        }

        return $opened;
    }

    private function ack(string $space, Ack $ack, int $now): void
    {
        $this->peerAcked[$space] = max($this->peerAcked[$space], $ack->largest);
        $ranges = array_reverse($ack->ranges);
        $index = 0;
        $progress = false;

        foreach ($this->unacked[$space] as $number => $frames) {
            while (isset($ranges[$index]) && $ranges[$index][1] < $number) {
                ++$index;
            }

            if (!isset($ranges[$index])) {
                break;
            }

            if ($number < $ranges[$index][0]) {
                continue;
            }

            $progress = true;
            $this->acked[$space][] = $number;
            unset($this->unacked[$space][$number]);

            if ($space === 'Application') {
                $this->ackLatency[$number] = $now - $this->sentAt[$number];
            }

            foreach ($frames as $frame) {
                if ($frame instanceof Crypto) {
                    $this->out[$space]->acked($frame->offset, \strlen($frame->data), false);
                } elseif ($frame instanceof HandshakeDone) {
                    $this->handshakeDoneAcked = true;
                } else {
                    $this->app?->acked($frame);
                }
            }
        }

        foreach (array_keys($this->unacked[$space]) as $number) {
            if ($number + self::PACKET_THRESHOLD <= $this->peerAcked[$space]) {
                $this->lose($space, $number);
            }
        }

        if ($progress) {
            $this->backoff = 0;
            $this->retransmitAt = null;
        }

        if (array_sum(array_map(count(...), $this->unacked)) === 0) {
            $this->retransmitAt = null;
        }
    }

    private function lose(string $space, int $number): void
    {
        foreach ($this->unacked[$space][$number] as $frame) {
            if ($frame instanceof Crypto) {
                $this->out[$space]->lost($frame->offset, \strlen($frame->data), false);
            } elseif ($frame instanceof HandshakeDone) {
                $this->handshakeDonePending = true;
            } else {
                $this->app?->lost($frame);
            }
        }

        unset($this->unacked[$space][$number]);
    }

    private function crypto(string $space, Crypto $frame): void
    {
        if ($frame->offset < $this->receivedEnd[$space]) {
            ++$this->duplicateCrypto;
        }

        $this->receivedEnd[$space] = max($this->receivedEnd[$space], $frame->offset + \strlen($frame->data));
        $this->in[$space]->add($frame->offset, $frame->data);
        $this->received[$space] .= $this->in[$space]->read();
        $message = $this->received[$space];

        if (\strlen($message) < 4 || \strlen($message) < 4 + (unpack('N', "\0" . substr($message, 1, 3))[1] ?? 0)) {
            return;
        }

        if ($space === 'Initial' && !$this->responded) {
            $this->respond($message);
        } elseif ($space === 'Handshake' && !$this->complete && $this->tls->verifyClientFinished($message)) {
            $this->complete = true;
            $this->handshakeDonePending = $this->confirm;

            if ($this->discardHandshake) {
                $this->read['Handshake'] = $this->write['Handshake'] = null;
                $this->unacked['Handshake'] = [];
            }

            $this->out['Application']->write(Tls13Server::ticket(), false);
        }
    }

    private function respond(string $clientHello): void
    {
        $this->responded = true;

        if ($this->tls->retryCookie !== null) {
            $this->out['Initial']->write($this->tls->helloRetryRequest($clientHello, null, str_repeat('c', $this->tls->retryCookie)), false);

            return;
        }

        $parameters = new TransportParameters(
            originalDestinationConnectionId: $this->originalDcid,
            maxIdleTimeout: 30_000,
            statelessResetToken: self::RESET_TOKEN,
            initialMaxData: 1 << 20,
            initialMaxStreamDataBidiLocal: 1 << 18,
            initialMaxStreamDataBidiRemote: 1 << 18,
            initialMaxStreamDataUni: 1 << 18,
            initialMaxStreamsBidi: 100,
            initialMaxStreamsUni: 3,
            maxAckDelay: 20,
            initialSourceConnectionId: self::SCID,
            retrySourceConnectionId: $this->retrySource,
        );
        $parameters = $this->parameters === null ? $parameters : ($this->parameters)($parameters);
        $this->tls->transportParameters = $parameters->encode();
        $this->app = new ServerStreams($parameters, TransportParameters::parseFromServer(Tls13Server::clientHello($clientHello)['extensions'][0x39] ?? ''), $this->echo);
        $response = $this->tls->respond($clientHello);
        $suite = $this->tls->suite;
        $this->read['Handshake'] = Keys::derive($suite, $response['handshake'][0]);
        $this->write['Handshake'] = Keys::derive($suite, $response['handshake'][1]);
        $this->read['Application'] = Keys::derive($suite, $response['application'][0]);
        $this->write['Application'] = Keys::derive($suite, $response['application'][1]);
        $this->keys = new KeyPhases($this->read['Application'], $this->write['Application']);
        $this->out['Initial']->write($response['hello'], false);
        $this->out['Handshake']->write($response['flight'], false);

        if ($this->handshakePackets > 0) {
            $this->chunk['Handshake'] = (int) ceil(\strlen($response['flight']) / $this->handshakePackets);
        } else {
            $this->chunk['Handshake'] = $this->datagramSize - 100;
        }

        if ($this->halfRtt) {
            $this->control['Application'][] = new Ping();
        }

        foreach ($this->extras as $space => $frames) {
            array_push($this->control[$space], ...$frames);
        }
    }

    private function flush(int $now): void
    {
        $packets = [];

        foreach (self::SPACES as $space) {
            while (($packet = $this->build($space, $now)) !== null) {
                $packets[] = [$space, $packet];
            }

            if ($space === 'Initial' && $this->foreign !== null && $packets !== [] && $this->write['Handshake'] !== null && !$this->extrasQueued) {
                $this->extrasQueued = true;
                $payload = FrameCodec::encode(new Crypto(0, str_repeat('x', 64)));
                $packet = ['Handshake', Packets::seal(PacketType::Handshake, $this->foreign === 'scid' ? $this->clientScid : self::FOREIGN_DCID, $this->foreign === 'scid' ? self::FOREIGN_DCID : self::SCID, '', 1_000, -1, $payload, $this->write['Handshake'])];

                if ($this->foreign === 'first') {
                    array_unshift($packets, $packet);
                } else {
                    $packets[] = $packet;
                }
            }
        }

        if ($this->handshakeFirst) {
            $later = $this->group(array_values(array_filter($packets, static fn(array $packet): bool => $packet[0] !== 'Initial')));
            $groups = [...($this->reverse ? array_reverse($later) : $later), ...$this->group(array_values(array_filter($packets, static fn(array $packet): bool => $packet[0] === 'Initial')))];
        } else {
            $groups = $this->group($packets);
        }

        foreach ($groups as $group) {
            $this->datagramTypes[] = array_column($group, 0);
            $this->queue[] = implode('', array_column($group, 1));
        }

        if ($this->versions !== null && $this->versionsLate && !$this->versionsSent && $groups !== []) {
            $this->versionsSent = true;
            $this->queue[] = $this->versionNegotiation((string) $this->originalDcid);
        }

        if ($this->retransmitAt === null && array_sum(array_map(count(...), $this->unacked)) > 0) {
            $this->retransmitAt = $now + (self::RETRANSMIT_NS << min($this->backoff, 10));
        }
    }

    /**
     * @param list<array{string, string}> $packets
     *
     * @return list<list<array{string, string}>>
     */
    private function group(array $packets): array
    {
        $groups = [];
        $current = [];
        $size = 0;

        foreach ($packets as $packet) {
            $length = \strlen($packet[1]);

            if ($current !== [] && ($this->handshakePackets > 0 || $size + $length > $this->datagramSize || $current[\count($current) - 1][0] === 'Application')) {
                $groups[] = $current;
                $current = [];
                $size = 0;
            }

            $current[] = $packet;
            $size += $length;
        }

        if ($current !== []) {
            $groups[] = $current;
        }

        return $groups;
    }

    private function build(string $space, int $now): ?string
    {
        $keys = $this->write[$space];

        if ($keys === null) {
            return null;
        }

        $frames = [];
        $payload = '';
        $eliciting = false;

        if ($this->acks[$space]->due(0) !== null) {
            $ack = $this->acks[$space]->frame($now, 3);

            if ($ack !== null) {
                $payload .= FrameCodec::encode($ack);
                $this->acks[$space]->sent();
            }
        }

        $crypto = $this->out[$space]->next($this->chunk[$space]);

        if ($crypto !== null) {
            $frame = new Crypto($crypto->offset, $crypto->data);
            $frames[] = $frame;
            $payload .= FrameCodec::encode($frame);
            $eliciting = true;
        }

        if ($space === 'Application' && $this->handshakeDonePending) {
            $this->handshakeDonePending = false;
            $this->control[$space][] = new HandshakeDone();
        }

        if ($space === 'Application' && $this->app !== null) {
            array_push($this->control[$space], ...$this->app->outbox());
        }

        foreach ($this->control[$space] as $frame) {
            $frames[] = $frame;
            $payload .= FrameCodec::encode($frame);
            $eliciting = true;
        }

        $this->control[$space] = [];

        while ($space === 'Application' && ($room = $this->streamPayload - \strlen($payload) - self::STREAM_FRAME_OVERHEAD) > 0 && ($stream = $this->app?->next($room)) instanceof Stream) {
            $frames[] = $stream;
            $payload .= FrameCodec::encode($stream);
            $eliciting = true;
        }

        if ($payload === '') {
            return null;
        }

        $number = $this->next[$space]++;

        if ($eliciting) {
            $this->unacked[$space][$number] = $frames;

            if ($space === 'Application') {
                $this->sentAt[$number] = $now;
            }
        }

        $type = match ($space) {
            'Initial' => PacketType::Initial,
            'Handshake' => PacketType::Handshake,
            default => PacketType::OneRtt,
        };

        return Packets::seal($type, $this->clientScid, self::SCID, $space === 'Initial' ? $this->initialToken : '', $number, $this->peerAcked[$space], $payload, $space === 'Application' ? $this->keys()->write : $keys, $space === 'Application' && $this->keys()->phase);
    }

    private function retryPacket(string $scid, string $token): string
    {
        $packet = "\xf0" . pack('N', 1) . \chr(\strlen($this->clientScid)) . $this->clientScid . \chr(\strlen($scid)) . $scid . $token;

        return $packet . RetryIntegrity::tag((string) $this->originalDcid, $packet);
    }

    private function versionNegotiation(string $dcid): string
    {
        return "\x80" . pack('N', 0) . \chr(\strlen($this->clientScid)) . $this->clientScid . \chr(\strlen($dcid)) . $dcid . pack('N*', ...($this->versions ?? []));
    }
}
