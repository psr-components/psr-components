<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\Internal\Tls13\Completed;
use PsrComponents\Http\Client\Internal\Tls13\Epoch;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeType;
use PsrComponents\Http\Client\Internal\Tls13\KeyShare;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Internal\Tls13\SecretsReady;
use PsrComponents\Http\Client\Internal\Tls13\Send;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tls;

const HANDSHAKE_CHANGE_CIPHER_SPEC = "\x14\x03\x03\x00\x01\x01";

/** @return list<Completed|SecretsReady|Send> */
function handshakeHello(Tls13Server $server, ClientHandshake $client): array
{
    return $client->receive(Epoch::Initial, $server->serverHello($client->start()));
}

/** @return list<Completed|SecretsReady|Send> */
function handshakeDuring(Tls13Server $server, ClientHandshake $client, Epoch $epoch, string $bytes): array
{
    return [...handshakeHello($server, $client), ...$client->receive($epoch, $bytes)];
}

/** @return list<Completed|SecretsReady|Send> */
function handshakeAfter(Tls13Server $server, ClientHandshake $client, string $bytes): array
{
    return [...$server->handshake($client), ...$client->receive(Epoch::Application, $bytes)];
}

it('completes a handshake with each suite', function (CipherSuite $suite): void {
    $server = new Tls13Server($suite);
    $client = Tls13Server::client();

    $handshake = $client->receive(Epoch::Initial, $server->serverHello($client->start()));
    $application = $client->receive(Epoch::Handshake, $server->flight());

    expect($handshake)->toEqual([new SecretsReady(Epoch::Handshake, $suite, ...$server->handshakeSecrets)])
        ->and(strlen($handshake[0]->client))->toBe($suite->hashLength())
        ->and($application)->toEqual([
            new SecretsReady(Epoch::Application, $suite, ...$server->applicationSecrets),
            new Send(Epoch::Handshake, $server->clientFlight()),
            new Completed('h3', Tls13Server::SERVER_PARAMETERS),
        ])
        ->and(strlen($application[0]->server))->toBe($suite->hashLength());
})->with(CipherSuite::cases());

it('offers the available suites and groups with one key share', function (bool $x25519, NamedGroup $group): void {
    $hello = Tls13Server::clientHello(Tls13Server::client(x25519: $x25519)->start());

    expect($hello['suites'])->toBe([0x1301, 0x1302, 0x1303])
        ->and($hello['groups'])->toBe($x25519 ? [0x001d, 0x0017] : [0x0017])
        ->and(array_keys($hello['shares']))->toBe([$group->value])
        ->and($hello['extensions'][0x0010])->toBe(Tls13Server::vector(2, Tls13Server::vector(1, 'h3')))
        ->and($hello['extensions'][0x0039])->toBe(Tls13Server::CLIENT_PARAMETERS);
})->with([
    'X25519' => [true, NamedGroup::X25519],
    'secp256r1 without X25519' => [false, NamedGroup::Secp256r1],
]);

it('sends the host lowercased without a trailing dot and validates it as given', function (): void {
    $hello = Tls13Server::clientHello(Tls13Server::client('LocalHost.')->start());

    expect($hello['extensions'][0x0000])->toBe(Tls13Server::vector(2, "\x00" . Tls13Server::vector(2, 'localhost')))
        ->and(new Tls13Server()->handshake(Tls13Server::client('LOCALHOST'))[3] ?? null)->toEqual(new Completed('h3', Tls13Server::SERVER_PARAMETERS))
        ->and(fn(): array => new Tls13Server()->handshake(Tls13Server::client('localhost.')))->toThrow(function (HandshakeFailure $failure): void {
            expect($failure->alert)->toBe(Alert::BadCertificate)
                ->and($failure->getMessage())->toContain('not valid for localhost.');
        });
});

it('retries with secp256r1 when asked', function (): void {
    $server = new Tls13Server();
    $client = Tls13Server::client();
    $first = $client->start();

    $retry = $client->receive(Epoch::Initial, $server->helloRetryRequest($first, NamedGroup::Secp256r1, 'cookie'));

    expect($retry)->toHaveCount(1)
        ->and($retry[0])->toBeInstanceOf(Send::class)
        ->and($retry[0]->epoch)->toBe(Epoch::Initial);

    $original = Tls13Server::clientHello($first);
    $second = Tls13Server::clientHello($retry[0]->bytes);

    expect(array_keys($second['shares']))->toBe([NamedGroup::Secp256r1->value])
        ->and(strlen($second['shares'][NamedGroup::Secp256r1->value]))->toBe(65)
        ->and($second['extensions'][0x002c])->toBe(Tls13Server::vector(2, 'cookie'))
        ->and($second['random'])->toBe($original['random'])
        ->and($second['suites'])->toBe($original['suites'])
        ->and($second['groups'])->toBe($original['groups']);

    $handshake = $client->receive(Epoch::Initial, $server->serverHello($retry[0]->bytes));
    $application = $client->receive(Epoch::Handshake, $server->flight());

    expect($handshake)->toEqual([new SecretsReady(Epoch::Handshake, CipherSuite::Aes128GcmSha256, ...$server->handshakeSecrets)])
        ->and($application)->toEqual([
            new SecretsReady(Epoch::Application, CipherSuite::Aes128GcmSha256, ...$server->applicationSecrets),
            new Send(Epoch::Handshake, $server->clientFlight()),
            new Completed('h3', Tls13Server::SERVER_PARAMETERS),
        ]);
});

it('keeps its key share when a retry asks only for a cookie', function (): void {
    $server = new Tls13Server(CipherSuite::Aes256GcmSha384);
    $client = Tls13Server::client();
    $first = $client->start();

    $retry = $client->receive(Epoch::Initial, $server->helloRetryRequest($first, null, 'cookie'));
    $second = Tls13Server::clientHello($retry[0]->bytes);

    expect($second['shares'])->toBe(Tls13Server::clientHello($first)['shares'])
        ->and($second['extensions'][0x002c])->toBe(Tls13Server::vector(2, 'cookie'));

    $events = [...$client->receive(Epoch::Initial, $server->serverHello($retry[0]->bytes)), ...$client->receive(Epoch::Handshake, $server->flight())];

    expect($events)->toEqual([
        new SecretsReady(Epoch::Handshake, CipherSuite::Aes256GcmSha384, ...$server->handshakeSecrets),
        new SecretsReady(Epoch::Application, CipherSuite::Aes256GcmSha384, ...$server->applicationSecrets),
        new Send(Epoch::Handshake, $server->clientFlight()),
        new Completed('h3', Tls13Server::SERVER_PARAMETERS),
    ]);
});

it('sends back the largest HelloRetryRequest cookie its ClientHello has room for', function (): void {
    $server = new Tls13Server();
    $client = Tls13Server::client();
    $first = $client->start();
    $cookie = str_repeat('c', 0xFFFF - 6 - array_sum(array_map(static fn(string $data): int => 4 + strlen($data), Tls13Server::clientHello($first)['extensions'])));

    $retry = $client->receive(Epoch::Initial, $server->helloRetryRequest($first, null, $cookie));

    expect($retry)->toHaveCount(1)
        ->and(Tls13Server::clientHello($retry[0]->bytes)['extensions'][0x002c])->toBe(Tls13Server::vector(2, $cookie));
});

it('refuses a HelloRetryRequest cookie too large to send back', function (int $excess): void {
    $server = new Tls13Server();
    $client = Tls13Server::client();
    $hello = $client->start();
    $length = 0xFFFF - 6 - array_sum(array_map(static fn(string $data): int => 4 + strlen($data), Tls13Server::clientHello($hello)['extensions'])) + $excess;
    $first = null;

    try {
        $client->receive(Epoch::Initial, $server->helloRetryRequest($hello, null, str_repeat('c', $length)));
    } catch (HandshakeFailure $failure) {
        $first = $failure;
    }

    expect($first?->alert)->toBe(Alert::IllegalParameter)
        ->and($first?->getMessage())->toBe(sprintf('the server sent a %d-byte cookie in its HelloRetryRequest; the ClientHello that returns it would carry %d bytes of extensions, and TLS allows 65535', $length, 0xFFFF + $excess))
        ->and(fn(): array => $client->receive(Epoch::Initial, ''))->toThrow(fn(HandshakeFailure $again) => expect($again)->toBe($first));
})->with(['one byte too large' => [1], 'as large as a handshake message may be' => [86]]);

it('latches any error raised while reading handshake bytes as internal_error', function (): void {
    $calls = 0;
    $error = new RuntimeException('no entropy');
    $client = Tls13Server::client(keyShare: static function (NamedGroup $group) use (&$calls, $error): KeyShare {
        return ++$calls === 1 ? KeyShare::generate($group) : throw $error;
    });
    $retry = new Tls13Server()->helloRetryRequest($client->start(), NamedGroup::Secp256r1);
    $first = null;

    try {
        $client->receive(Epoch::Initial, $retry);
    } catch (HandshakeFailure $failure) {
        $first = $failure;
    }

    expect($first?->alert)->toBe(Alert::InternalError)
        ->and($first?->getPrevious())->toBe($error)
        ->and($first?->getMessage())->toBe('the TLS handshake stopped on an error of this client\'s own (RuntimeException: no entropy). This is a defect in psr-components/http-client; please report it')
        ->and(fn(): array => $client->receive(Epoch::Initial, ''))->toThrow(fn(HandshakeFailure $again) => expect($again)->toBe($first));
});

it('answers a certificate request with an empty certificate', function (string $extensions): void {
    $server = new Tls13Server(certificateRequest: '', certificateRequestExtensions: $extensions);

    $events = $server->handshake(Tls13Server::client());

    expect($events[2])->toEqual(new Send(Epoch::Handshake, $server->clientFlight()))
        ->and($events[2]->bytes)->toStartWith(Tls13Server::message(HandshakeType::Certificate, Tls13Server::vector(1, '') . Tls13Server::vector(3, '')))
        ->and($events[3])->toEqual(new Completed('h3', Tls13Server::SERVER_PARAMETERS));
})->with([
    'signature_algorithms only' => [Tls13Server::SIGNATURE_ALGORITHMS],
    'signature_algorithms beside an extension it does not know' => [Tls13Server::extension(0xfafa, 'unknown') . Tls13Server::SIGNATURE_ALGORITHMS],
]);

it('accepts an empty server_name echo for the name it sent', function (): void {
    expect(new Tls13Server(echoServerName: true)->handshake(Tls13Server::client())[3] ?? null)->toEqual(new Completed('h3', Tls13Server::SERVER_PARAMETERS));
});

it('fails each server mistake with its alert', function (Closure $play, Alert $alert): void {
    $server = new Tls13Server();
    $client = Tls13Server::client();

    expect(fn(): array => $play($server, $client))->toThrow(function (HandshakeFailure $failure) use ($alert): void {
        expect($failure->alert)->toBe($alert);
    });
})->with([
    'an ALPN value never offered' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(alpn: 'h2')->handshake($client), Alert::NoApplicationProtocol],
    'no transport parameters' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(transportParameters: null)->handshake($client), Alert::MissingExtension],
    'a forged Finished' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(forgeFinished: true)->handshake($client), Alert::DecryptError],
    'a forged signature' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(forgeSignature: true)->handshake($client), Alert::DecryptError],
    'an untrusted certificate' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(trusted: false)->handshake($client), Alert::BadCertificate],
    'an unoffered suite' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(CipherSuite::Aes256GcmSha384)->handshake(Tls13Server::client(ciphers: ['aes-128-gcm', 'aes-128-ecb'])), Alert::IllegalParameter],
    'a key share in a group the client sent none for' => [static fn(Tls13Server $server, ClientHandshake $client): array => $client->receive(Epoch::Initial, $server->serverHello($client->start(), NamedGroup::Secp256r1)), Alert::IllegalParameter],
    'a ServerHello at the Handshake level' => [static fn(Tls13Server $server, ClientHandshake $client): array => $client->receive(Epoch::Handshake, $server->serverHello($client->start())), Alert::UnexpectedMessage],
    'a message before the handshake starts' => [static fn(Tls13Server $server, ClientHandshake $client): array => $client->receive(Epoch::Initial, Tls13Server::message(HandshakeType::ServerHello, '')), Alert::UnexpectedMessage],
    'the encrypted flight at the Initial level' => [static fn(Tls13Server $server, ClientHandshake $client): array => [...handshakeHello($server, $client), ...$client->receive(Epoch::Initial, $server->flight())], Alert::UnexpectedMessage],
    'the encrypted flight at the Application level' => [static fn(Tls13Server $server, ClientHandshake $client): array => [...handshakeHello($server, $client), ...$client->receive(Epoch::Application, $server->flight())], Alert::UnexpectedMessage],
    'a second HelloRetryRequest' => [static fn(Tls13Server $server, ClientHandshake $client): array => $client->receive(Epoch::Initial, $server->helloRetryRequest($client->receive(Epoch::Initial, $server->helloRetryRequest($client->start(), NamedGroup::Secp256r1))[0]->bytes, NamedGroup::Secp256r1)), Alert::UnexpectedMessage],
    'a retry for the group already shared' => [static fn(Tls13Server $server, ClientHandshake $client): array => $client->receive(Epoch::Initial, $server->helloRetryRequest($client->start(), NamedGroup::X25519)), Alert::IllegalParameter],
    'a retry for a group never offered' => [static fn(Tls13Server $server, ClientHandshake $client): array => ($only = Tls13Server::client(secp256r1: false))->receive(Epoch::Initial, $server->helloRetryRequest($only->start(), NamedGroup::Secp256r1)), Alert::IllegalParameter],
    'a ServerHello changing the retry suite' => [static function (Tls13Server $server, ClientHandshake $client): array {
        $retry = $client->receive(Epoch::Initial, $server->helloRetryRequest($client->start(), NamedGroup::Secp256r1));
        $server->suite = CipherSuite::Aes256GcmSha384;

        return $client->receive(Epoch::Initial, $server->serverHello($retry[0]->bytes));
    }, Alert::IllegalParameter],
    'a ChangeCipherSpec after the ServerHello' => [static fn(Tls13Server $server, ClientHandshake $client): array => $client->receive(Epoch::Initial, $server->serverHello($client->start()) . HANDSHAKE_CHANGE_CIPHER_SPEC), Alert::UnexpectedMessage],
    'a ChangeCipherSpec before the encrypted flight' => [static fn(Tls13Server $server, ClientHandshake $client): array => [...handshakeHello($server, $client), ...$client->receive(Epoch::Handshake, HANDSHAKE_CHANGE_CIPHER_SPEC), ...$client->receive(Epoch::Handshake, $server->flight())], Alert::UnexpectedMessage],
    'a KeyUpdate during the handshake' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeDuring($server, $client, Epoch::Handshake, Tls13Server::message(HandshakeType::KeyUpdate, "\x00")), Alert::UnexpectedMessage],
    'a KeyUpdate after the handshake' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeAfter($server, $client, Tls13Server::message(HandshakeType::KeyUpdate, "\x00")), Alert::UnexpectedMessage],
    'a ClientHello' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeDuring($server, $client, Epoch::Handshake, Tls13Server::message(HandshakeType::ClientHello, '')), Alert::UnexpectedMessage],
    'an EndOfEarlyData' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeDuring($server, $client, Epoch::Handshake, Tls13Server::message(HandshakeType::EndOfEarlyData, '')), Alert::UnexpectedMessage],
    'a MessageHash' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeDuring($server, $client, Epoch::Handshake, Tls13Server::message(HandshakeType::MessageHash, str_repeat("\x00", 32))), Alert::DecodeError],
    'a Finished before the certificate' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeDuring($server, $client, Epoch::Handshake, Tls13Server::message(HandshakeType::Finished, str_repeat("\x00", 32))), Alert::UnexpectedMessage],
    'a CertificateRequest with a request context' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(certificateRequest: 'context')->handshake($client), Alert::IllegalParameter],
    'a CertificateRequest without signature_algorithms' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(certificateRequest: '', certificateRequestExtensions: Tls13Server::extension(0x2f, ''))->handshake($client), Alert::MissingExtension],
    'a CertificateRequest with an empty signature_algorithms list' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(certificateRequest: '', certificateRequestExtensions: Tls13Server::extension(0x0d, Tls13Server::vector(2, '')))->handshake($client), Alert::DecodeError],
    'a CertificateRequest with half a signature scheme' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(certificateRequest: '', certificateRequestExtensions: Tls13Server::extension(0x0d, Tls13Server::vector(2, "\x04\x03\x08")))->handshake($client), Alert::DecodeError],
    'a CertificateRequest with bytes after its signature schemes' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(certificateRequest: '', certificateRequestExtensions: Tls13Server::extension(0x0d, Tls13Server::vector(2, "\x04\x03") . "\x00"))->handshake($client), Alert::DecodeError],
    'an empty server_name echo when no server name was sent' => [static fn(Tls13Server $server, ClientHandshake $client): array => new Tls13Server(echoServerName: true)->handshake(Tls13Server::client('127.0.0.1')), Alert::UnsupportedExtension],
    'a CertificateRequest after the handshake' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeAfter($server, $client, Tls13Server::message(HandshakeType::CertificateRequest, "\x00\x00\x00")), Alert::UnexpectedMessage],
    'a truncated session ticket' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeAfter($server, $client, Tls13Server::message(HandshakeType::NewSessionTicket, "\x00\x00")), Alert::DecodeError],
    'an empty session ticket' => [static fn(Tls13Server $server, ClientHandshake $client): array => handshakeAfter($server, $client, Tls13Server::ticket('')), Alert::DecodeError],
    'bytes after the ServerHello in its delivery' => [static fn(Tls13Server $server, ClientHandshake $client): array => $client->receive(Epoch::Initial, $server->serverHello($client->start()) . "\x08\x00\x00"), Alert::UnexpectedMessage],
    'Initial bytes after the ServerHello' => [static fn(Tls13Server $server, ClientHandshake $client): array => [...handshakeHello($server, $client), ...$client->receive(Epoch::Initial, "\x08")], Alert::UnexpectedMessage],
    'bytes after the Finished in its delivery' => [static fn(Tls13Server $server, ClientHandshake $client): array => [...handshakeHello($server, $client), ...$client->receive(Epoch::Handshake, $server->flight() . "\x04\x00")], Alert::UnexpectedMessage],
    'Handshake bytes after the Finished' => [static fn(Tls13Server $server, ClientHandshake $client): array => [...$server->handshake($client), ...$client->receive(Epoch::Handshake, "\x04")], Alert::UnexpectedMessage],
    'Initial bytes after the Finished' => [static fn(Tls13Server $server, ClientHandshake $client): array => [...$server->handshake($client), ...$client->receive(Epoch::Initial, "\x02")], Alert::UnexpectedMessage],
]);

it('names the level whose bytes were left unread when keys moved on', function (): void {
    $server = new Tls13Server();
    $client = Tls13Server::client();

    expect(fn(): array => $client->receive(Epoch::Initial, $server->serverHello($client->start()) . "\x08"))
        ->toThrow(HandshakeFailure::class, 'the server left 1 byte unread at the Initial level after the handshake moved to the Handshake level');
});

it('holds a partial message at a level the handshake has not reached', function (): void {
    $server = new Tls13Server();
    $client = Tls13Server::client();
    $hello = $server->serverHello($client->start());

    $early = $client->receive(Epoch::Handshake, "\x08\x00");
    $handshake = $client->receive(Epoch::Initial, $hello);
    $flight = $server->flight();

    expect($early)->toBe([])
        ->and($handshake)->toHaveCount(1)
        ->and(substr($flight, 0, 2))->toBe("\x08\x00")
        ->and($client->receive(Epoch::Handshake, substr($flight, 2))[2] ?? null)->toEqual(new Completed('h3', Tls13Server::SERVER_PARAMETERS));
});

it('takes empty deliveries at levels the handshake has left', function (): void {
    $client = Tls13Server::client();
    new Tls13Server()->handshake($client);

    expect($client->receive(Epoch::Initial, ''))->toBe([])
        ->and($client->receive(Epoch::Handshake, ''))->toBe([]);
});

it('yields the same events whatever the byte boundaries', function (): void {
    $private = str_repeat("\x07", 32);
    $client = static fn(): ClientHandshake => Tls13Server::client(
        keyShare: static fn(NamedGroup $group): KeyShare => KeyShare::fromPrivate($group, $private),
        random: static fn(int $length): string => str_repeat("\x2a", $length),
    );
    $server = new Tls13Server(certificateRequest: '');
    $reference = $client();
    $clientHello = $reference->start();
    $hello = $server->serverHello($clientHello);
    $flight = $server->flight();
    $whole = [...$reference->receive(Epoch::Initial, $hello), ...$reference->receive(Epoch::Handshake, $flight)];

    expect($whole)->toHaveCount(4)
        ->and($whole[3])->toBeInstanceOf(Completed::class);

    for ($offset = 0; $offset <= strlen($flight); ++$offset) {
        $split = $client();

        expect($split->start())->toBe($clientHello)
            ->and([
                ...$split->receive(Epoch::Initial, $hello),
                ...$split->receive(Epoch::Handshake, substr($flight, 0, $offset)),
                ...$split->receive(Epoch::Handshake, substr($flight, $offset)),
            ])->toEqual($whole);
    }

    $bytewise = $client();
    $bytewise->start();
    $events = [];

    foreach ([Epoch::Initial->name => $hello, Epoch::Handshake->name => $flight] as $level => $bytes) {
        foreach (str_split($bytes) as $byte) {
            $events = [...$events, ...$bytewise->receive($level === Epoch::Initial->name ? Epoch::Initial : Epoch::Handshake, $byte)];
        }
    }

    expect($events)->toEqual($whole);
});

it('drops a session ticket after completion', function (): void {
    $client = Tls13Server::client();
    new Tls13Server()->handshake($client);
    $tickets = Tls13Server::ticket() . Tls13Server::ticket('second ticket');

    expect($client->receive(Epoch::Application, substr($tickets, 0, 10)))->toBe([])
        ->and($client->receive(Epoch::Application, substr($tickets, 10)))->toBe([])
        ->and($client->receive(Epoch::Application, ''))->toBe([]);
});

it('refuses a configuration it cannot offer', function (Closure $configure): void {
    $configure();
})->with([
    'no ALPN' => [static fn(): ClientHandshake => Tls13Server::client(alpn: [])],
    'no cipher suite' => [static fn(): ClientHandshake => Tls13Server::client(ciphers: [])],
    'no key exchange group' => [static fn(): ClientHandshake => Tls13Server::client(x25519: false, secp256r1: false)],
])->throws(LogicException::class);

it('fails every later call with its first failure', function (): void {
    $server = new Tls13Server();
    $client = Tls13Server::client();
    $hello = $server->serverHello($client->start());
    $first = null;

    try {
        $client->receive(Epoch::Initial, Tls13Server::message(HandshakeType::Finished, ''));
    } catch (HandshakeFailure $failure) {
        $first = $failure;
    }

    expect($first?->alert)->toBe(Alert::UnexpectedMessage)
        ->and(fn(): array => $client->receive(Epoch::Initial, $hello))->toThrow(fn(HandshakeFailure $again) => expect($again)->toBe($first))
        ->and(fn(): array => $client->receive(Epoch::Handshake, ''))->toThrow(fn(HandshakeFailure $again) => expect($again)->toBe($first));
});

it('fails start() after a failure before it', function (): void {
    $client = Tls13Server::client();

    expect(fn(): array => $client->receive(Epoch::Initial, Tls13Server::message(HandshakeType::ServerHello, '')))->toThrow(HandshakeFailure::class)
        ->and(fn(): string => $client->start())->toThrow(HandshakeFailure::class, 'the server sent ServerHello at the Initial level, where the client expects nothing');
});

it('starts only once', function (): void {
    $client = Tls13Server::client();
    $client->start();
    $client->start();
})->throws(LogicException::class, 'already started');

it('writes the four NSS key log lines as the secrets become available', function (): void {
    $lines = [];
    $random = str_repeat("\x2a", 32);
    $server = new Tls13Server(CipherSuite::ChaCha20Poly1305Sha256);
    $client = Tls13Server::client(random: static fn(int $length): string => substr($random, 0, $length), keyLog: static function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    $client->receive(Epoch::Initial, $server->serverHello($client->start()));

    expect($lines)->toBe([
        'CLIENT_HANDSHAKE_TRAFFIC_SECRET ' . bin2hex($random) . ' ' . bin2hex($server->handshakeSecrets[0]) . "\n",
        'SERVER_HANDSHAKE_TRAFFIC_SECRET ' . bin2hex($random) . ' ' . bin2hex($server->handshakeSecrets[1]) . "\n",
    ]);

    $client->receive(Epoch::Handshake, $server->flight());

    expect($lines)->toHaveCount(4)
        ->and($lines[2])->toBe('CLIENT_TRAFFIC_SECRET_0 ' . bin2hex($random) . ' ' . bin2hex($server->applicationSecrets[0]) . "\n")
        ->and($lines[3])->toBe('SERVER_TRAFFIC_SECRET_0 ' . bin2hex($random) . ' ' . bin2hex($server->applicationSecrets[1]) . "\n");
});

it('offers only the cipher suites it is given, each once, in that order', function (array $requested, array $offered): void {
    $hello = Tls13Server::clientHello(Tls13Server::client(suites: $requested)->start());

    expect($hello['suites'])->toBe($offered);
})->with([
    'ChaCha20 only' => [[CipherSuite::ChaCha20Poly1305Sha256], [0x1303]],
    'reordered' => [[CipherSuite::ChaCha20Poly1305Sha256, CipherSuite::Aes128GcmSha256], [0x1303, 0x1301]],
    'a repeated suite' => [[CipherSuite::ChaCha20Poly1305Sha256, CipherSuite::Aes128GcmSha256, CipherSuite::ChaCha20Poly1305Sha256, CipherSuite::Aes128GcmSha256], [0x1303, 0x1301]],
]);

it('offers only the requested suites this PHP supports', function (): void {
    $client = new ClientHandshake('localhost', ['h3'], Tls13Server::CLIENT_PARAMETERS, new CertificateValidator(new Tls(caFile: Certificates::authority()['caFile'])), new Capabilities(['aes-128-gcm', 'aes-128-ecb'], true, true, true, true), suites: [CipherSuite::Aes256GcmSha384, CipherSuite::Aes128GcmSha256]);

    expect(Tls13Server::clientHello($client->start())['suites'])->toBe([0x1301]);
});

it('refuses a list of suites this PHP supports none of', function (): void {
    new ClientHandshake('localhost', ['h3'], Tls13Server::CLIENT_PARAMETERS, new CertificateValidator(new Tls(caFile: Certificates::authority()['caFile'])), new Capabilities(['aes-128-gcm', 'aes-128-ecb'], true, true, true, true), suites: [CipherSuite::ChaCha20Poly1305Sha256, CipherSuite::Aes256GcmSha384]);
})->throws(LogicException::class, 'ChaCha20Poly1305Sha256, Aes256GcmSha384');
