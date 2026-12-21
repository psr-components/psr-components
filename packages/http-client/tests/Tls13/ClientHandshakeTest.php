<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Alert;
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
use PsrComponents\Http\Client\Tests\Support\Tls13Server;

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

it('answers a certificate request with an empty certificate', function (): void {
    $server = new Tls13Server(certificateRequest: 'request context');

    $events = $server->handshake(Tls13Server::client());

    expect($events[2])->toEqual(new Send(Epoch::Handshake, $server->clientFlight()))
        ->and($events[2]->bytes)->toStartWith(Tls13Server::message(HandshakeType::Certificate, Tls13Server::vector(1, 'request context') . Tls13Server::vector(3, '')))
        ->and($events[3])->toEqual(new Completed('h3', Tls13Server::SERVER_PARAMETERS));
});

it('fails each server mistake with its alert', function (string $mistake, Alert $alert): void {
    $server = new Tls13Server();
    $client = Tls13Server::client();
    $changeCipherSpec = "\x14\x03\x03\x00\x01\x01";
    $hello = fn(): array => $client->receive(Epoch::Initial, $server->serverHello($client->start()));
    $during = fn(Epoch $epoch, string $bytes): array => [...$hello(), ...$client->receive($epoch, $bytes)];
    $after = fn(string $bytes): array => [...$server->handshake($client), ...$client->receive(Epoch::Application, $bytes)];

    $play = match ($mistake) {
        'an ALPN value never offered' => fn(): array => new Tls13Server(alpn: 'h2')->handshake($client),
        'no transport parameters' => fn(): array => new Tls13Server(transportParameters: null)->handshake($client),
        'a forged Finished' => fn(): array => new Tls13Server(forgeFinished: true)->handshake($client),
        'a forged signature' => fn(): array => new Tls13Server(forgeSignature: true)->handshake($client),
        'an untrusted certificate' => fn(): array => new Tls13Server(trusted: false)->handshake($client),
        'an unoffered suite' => fn(): array => new Tls13Server(CipherSuite::Aes256GcmSha384)->handshake(Tls13Server::client(ciphers: ['aes-128-gcm', 'aes-128-ecb'])),
        'a key share in a group the client sent none for' => fn(): array => $client->receive(Epoch::Initial, $server->serverHello($client->start(), NamedGroup::Secp256r1)),
        'a ServerHello at the Handshake level' => fn(): array => $client->receive(Epoch::Handshake, $server->serverHello($client->start())),
        'a message before the handshake starts' => fn(): array => $client->receive(Epoch::Initial, Tls13Server::message(HandshakeType::ServerHello, '')),
        'the encrypted flight at the Initial level' => fn(): array => [...$hello(), ...$client->receive(Epoch::Initial, $server->flight())],
        'the encrypted flight at the Application level' => fn(): array => [...$hello(), ...$client->receive(Epoch::Application, $server->flight())],
        'a second HelloRetryRequest' => fn(): array => $client->receive(Epoch::Initial, $server->helloRetryRequest($client->receive(Epoch::Initial, $server->helloRetryRequest($client->start(), NamedGroup::Secp256r1))[0]->bytes, NamedGroup::Secp256r1)),
        'a retry for the group already shared' => fn(): array => $client->receive(Epoch::Initial, $server->helloRetryRequest($client->start(), NamedGroup::X25519)),
        'a retry for a group never offered' => fn(): array => ($only = Tls13Server::client(secp256r1: false))->receive(Epoch::Initial, $server->helloRetryRequest($only->start(), NamedGroup::Secp256r1)),
        'a ServerHello changing the retry suite' => function () use ($server, $client): array {
            $retry = $client->receive(Epoch::Initial, $server->helloRetryRequest($client->start(), NamedGroup::Secp256r1));
            $server->suite = CipherSuite::Aes256GcmSha384;

            return $client->receive(Epoch::Initial, $server->serverHello($retry[0]->bytes));
        },
        'a ChangeCipherSpec after the ServerHello' => fn(): array => $client->receive(Epoch::Initial, $server->serverHello($client->start()) . $changeCipherSpec),
        'a ChangeCipherSpec before the encrypted flight' => fn(): array => [...$hello(), ...$client->receive(Epoch::Handshake, $changeCipherSpec), ...$client->receive(Epoch::Handshake, $server->flight())],
        'a KeyUpdate during the handshake' => fn(): array => $during(Epoch::Handshake, Tls13Server::message(HandshakeType::KeyUpdate, "\x00")),
        'a KeyUpdate after the handshake' => fn(): array => $after(Tls13Server::message(HandshakeType::KeyUpdate, "\x00")),
        'a ClientHello' => fn(): array => $during(Epoch::Handshake, Tls13Server::message(HandshakeType::ClientHello, '')),
        'an EndOfEarlyData' => fn(): array => $during(Epoch::Handshake, Tls13Server::message(HandshakeType::EndOfEarlyData, '')),
        'a MessageHash' => fn(): array => $during(Epoch::Handshake, Tls13Server::message(HandshakeType::MessageHash, str_repeat("\x00", 32))),
        'a Finished before the certificate' => fn(): array => $during(Epoch::Handshake, Tls13Server::message(HandshakeType::Finished, str_repeat("\x00", 32))),
        'a CertificateRequest after the handshake' => fn(): array => $after(Tls13Server::message(HandshakeType::CertificateRequest, "\x00\x00\x00")),
        'a truncated session ticket' => fn(): array => $after(Tls13Server::message(HandshakeType::NewSessionTicket, "\x00\x00")),
        'an empty session ticket' => fn(): array => $after(Tls13Server::ticket('')),
        'bytes after the ServerHello in its delivery' => fn(): array => $client->receive(Epoch::Initial, $server->serverHello($client->start()) . "\x08\x00\x00"),
        'Initial bytes after the ServerHello' => fn(): array => [...$hello(), ...$client->receive(Epoch::Initial, "\x08")],
        'bytes after the Finished in its delivery' => fn(): array => [...$hello(), ...$client->receive(Epoch::Handshake, $server->flight() . "\x04\x00")],
        'Handshake bytes after the Finished' => fn(): array => [...$server->handshake($client), ...$client->receive(Epoch::Handshake, "\x04")],
        'Initial bytes after the Finished' => fn(): array => [...$server->handshake($client), ...$client->receive(Epoch::Initial, "\x02")],
        default => throw new LogicException('Unknown mistake ' . $mistake),
    };

    expect($play)->toThrow(function (HandshakeFailure $failure) use ($alert): void {
        expect($failure->alert)->toBe($alert);
    });
})->with([
    'an ALPN value never offered' => ['an ALPN value never offered', Alert::NoApplicationProtocol],
    'no transport parameters' => ['no transport parameters', Alert::MissingExtension],
    'a forged Finished' => ['a forged Finished', Alert::DecryptError],
    'a forged signature' => ['a forged signature', Alert::DecryptError],
    'an untrusted certificate' => ['an untrusted certificate', Alert::BadCertificate],
    'an unoffered suite' => ['an unoffered suite', Alert::IllegalParameter],
    'a key share in a group the client sent none for' => ['a key share in a group the client sent none for', Alert::IllegalParameter],
    'a ServerHello at the Handshake level' => ['a ServerHello at the Handshake level', Alert::UnexpectedMessage],
    'a message before the handshake starts' => ['a message before the handshake starts', Alert::UnexpectedMessage],
    'the encrypted flight at the Initial level' => ['the encrypted flight at the Initial level', Alert::UnexpectedMessage],
    'the encrypted flight at the Application level' => ['the encrypted flight at the Application level', Alert::UnexpectedMessage],
    'a second HelloRetryRequest' => ['a second HelloRetryRequest', Alert::UnexpectedMessage],
    'a retry for the group already shared' => ['a retry for the group already shared', Alert::IllegalParameter],
    'a retry for a group never offered' => ['a retry for a group never offered', Alert::IllegalParameter],
    'a ServerHello changing the retry suite' => ['a ServerHello changing the retry suite', Alert::IllegalParameter],
    'a ChangeCipherSpec after the ServerHello' => ['a ChangeCipherSpec after the ServerHello', Alert::UnexpectedMessage],
    'a ChangeCipherSpec before the encrypted flight' => ['a ChangeCipherSpec before the encrypted flight', Alert::UnexpectedMessage],
    'a KeyUpdate during the handshake' => ['a KeyUpdate during the handshake', Alert::UnexpectedMessage],
    'a KeyUpdate after the handshake' => ['a KeyUpdate after the handshake', Alert::UnexpectedMessage],
    'a ClientHello' => ['a ClientHello', Alert::UnexpectedMessage],
    'an EndOfEarlyData' => ['an EndOfEarlyData', Alert::UnexpectedMessage],
    'a MessageHash' => ['a MessageHash', Alert::UnexpectedMessage],
    'a Finished before the certificate' => ['a Finished before the certificate', Alert::UnexpectedMessage],
    'a CertificateRequest after the handshake' => ['a CertificateRequest after the handshake', Alert::UnexpectedMessage],
    'a truncated session ticket' => ['a truncated session ticket', Alert::DecodeError],
    'an empty session ticket' => ['an empty session ticket', Alert::DecodeError],
    'bytes after the ServerHello in its delivery' => ['bytes after the ServerHello in its delivery', Alert::UnexpectedMessage],
    'Initial bytes after the ServerHello' => ['Initial bytes after the ServerHello', Alert::UnexpectedMessage],
    'bytes after the Finished in its delivery' => ['bytes after the Finished in its delivery', Alert::UnexpectedMessage],
    'Handshake bytes after the Finished' => ['Handshake bytes after the Finished', Alert::UnexpectedMessage],
    'Initial bytes after the Finished' => ['Initial bytes after the Finished', Alert::UnexpectedMessage],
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

it('refuses a configuration it cannot offer', function (string $problem): void {
    match ($problem) {
        'no ALPN' => Tls13Server::client(alpn: []),
        'no cipher suite' => Tls13Server::client(ciphers: []),
        'no key exchange group' => Tls13Server::client(x25519: false, secp256r1: false),
        default => throw new RuntimeException('Unknown problem ' . $problem),
    };
})->with(['no ALPN', 'no cipher suite', 'no key exchange group'])->throws(LogicException::class);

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
