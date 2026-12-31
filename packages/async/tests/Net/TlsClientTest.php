<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\MissingExtension;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Exceptions\TlsFailed;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Io;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Testing\Loopback;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Busy;
use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Certificates;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\ScriptedOperations;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Tls;
use PsrComponents\Async\Tests\Support\Watched;
use PsrComponents\Async\Tests\Support\Writability;

beforeEach(function (): void {
    if (!extension_loaded('openssl')) {
        $this->markTestSkipped('ext-openssl is not loaded');
    }
});

afterEach(function (): void {
    Extensions::$hidden = [];
});

it('finishes a handshake that starts with a full send buffer', function (Closure $run): void {
    $version = $run(static function (): ?string {
        $certificate = Certificates::issue(['localhost']);
        [$listener, $port] = Tls::listen();
        $near = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1, STREAM_CLIENT_CONNECT, stream_context_create());
        $far = Tls::accept($listener);
        expect($near)->not->toBeFalse()->and($far)->not->toBeFalse();
        stream_set_blocking($near, false);
        stream_set_blocking($far, false);
        $queued = 0;

        while (($sent = (int) @fwrite($near, str_repeat('p', 8_192))) > 0) {
            $queued += $sent;
        }

        $client = Sockets::adopt($near);

        return Scope::open(static function (Scope $scope) use ($client, $far, $queued, $certificate): ?string {
            $scope->spawn(static function () use ($far, $queued, $certificate): void {
                Task::sleep(0.05);
                Tls::drain($far, $queued);
                Tls::serve($far, ['local_cert' => $certificate->both]);
            });
            $client->secure(new TlsClient('localhost', caFile: $certificate->both), timeout: 2);

            return $client->tls?->version;
        });
    });

    expect($version)->toBe('TLSv1.3');
})->with(Backends::runners());

it('tells a reset from a clean end from a stream cut short, and a lost peer from a full buffer', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        $seen = [];

        foreach (['clean', 'cut short', 'reset', 'reset, then a write'] as $ending) {
            [$client, $peer, $copying, $leg] = Tls::throughRelay($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
            fwrite($peer, 'last');
            $seen[$ending] = [$client->read(timeout: 1)];

            if ($ending === 'clean') {
                fclose($peer);
            } else {
                $copying->cancel();

                if ($ending !== 'cut short') {
                    $client->write('never forwarded', timeout: 1);
                    $leg->read(1, timeout: 1);
                }

                $leg->close();
            }

            try {
                if ($ending === 'reset, then a write') {
                    $client->write('x', timeout: 1);
                }

                $seen[$ending][] = $client->read(timeout: 1);
                $seen[$ending][] = $client->read(timeout: 1);
            } catch (ConnectionLost $lost) {
                $seen[$ending][] = $lost->remote === $client->remote;
            }

            $client->close();
        }

        return $seen;
    }));

    expect($seen)->toBe([
        'clean' => ['last', '', ''],
        'cut short' => ['last', '', ''],
        'reset' => ['last', true],
        'reset, then a write' => ['last', true],
    ]);
})->with(Backends::runners());

it('says on one line why a secured connection was lost, with the lines of OpenSSL\'s errors joined', function (Closure $run): void {
    $message = $run(static fn(): string => Scope::open(static function (Scope $scope): string {
        $certificate = Certificates::issue(['localhost']);
        [$client, $peer, $copying, $leg] = Tls::throughRelay($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $leg->write("\x17\x03\x03\x00\x20" . str_repeat('A', 32));

        try {
            $client->read(timeout: 1);
            $message = 'read';
        } catch (ConnectionLost $lost) {
            $message = $lost->getMessage();
        }

        $copying->cancel();
        $client->close();
        fclose($peer);

        return $message;
    }));

    expect($message)->toContain('was lost')->toContain('OpenSSL Error messages: error:')
        ->and(preg_match('/[^\x20-\x7e]/', $message))->toBe(0);
})->with(Backends::runners());

it('verifies the chain and the name, and reports what was negotiated', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, $serving] = Tls::pair($scope, ['local_cert' => $certificate->both]);
        $before = $client->tls;
        $client->secure(new TlsClient('localhost', caFile: $certificate->both), timeout: 1);
        $server = $serving->await();
        expect($server)->toBeResource();
        $client->write('ping');
        $heard = '';

        while (strlen($heard) < 4 && Io::readable($server, 1)) {
            $heard .= (string) fread($server, 4);
        }

        fwrite($server, 'pong');
        $seen = [$before, $client->tls?->version, $client->tls?->cipher !== '', $client->tls?->alpn, $heard, $client->read(timeout: 1)];
        $client->close();

        return $seen;
    }));

    expect($seen)->toBe([null, 'TLSv1.3', true, null, 'ping', 'pong']);
})->with(Backends::runners());

it('refuses a certificate for another name, naming the name it expected, and closes', function (Closure $run): void {
    $run(static fn() => Scope::open(static function (Scope $scope): void {
        $certificate = Certificates::issue(['localhost']);
        [$client] = Tls::pair($scope, ['local_cert' => $certificate->both]);

        expect(static fn() => $client->secure(new TlsClient('other.test', caFile: $certificate->both), timeout: 1))->toThrow(static function (TlsFailed $failed) use ($client): void {
            expect($failed->peer)->toBe($client->remote)
                ->and($client->remote)->not->toBe('')
                ->and($failed->getMessage())->toContain('other.test')
                ->and($failed->reason)->toContain('other.test')
                ->and($failed->getMessage())->toContain($failed->reason);
        })
            ->and(static fn() => $client->read(timeout: 1))->toThrow(SocketClosed::class);
    }));
})->with(Backends::runners());

it('refuses a certificate no CA it was given signed', function (Closure $run): void {
    $run(static fn() => Scope::open(static function (Scope $scope): void {
        $certificate = Certificates::issue(['localhost']);
        [$client] = Tls::pair($scope, ['local_cert' => $certificate->both]);

        expect(static fn() => $client->secure(new TlsClient('localhost'), timeout: 1))->toThrow(static function (TlsFailed $failed): void {
            expect($failed->getMessage())->toContain('certificate verify failed')
                ->and($failed->getMessage())->toContain('OpenSSL Error messages: error:')
                ->and($failed->getMessage())->not->toContain('\x0a');
        });
    }));
})->with(Backends::runners());

it('with no name, wants the certificate to name the address', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $forAddress = Certificates::issue([], ['127.0.0.1']);
        [$client] = Tls::pair($scope, ['local_cert' => $forAddress->both]);
        $client->secure(new TlsClient(caFile: $forAddress->both), timeout: 1);
        $seen = [$client->tls?->version];
        $client->close();

        $forName = Certificates::issue(['localhost']);
        [$client] = Tls::pair($scope, ['local_cert' => $forName->both]);

        try {
            $client->secure(new TlsClient(caFile: $forName->both), timeout: 1);
        } catch (TlsFailed $failed) {
            $seen[] = $failed->getMessage();
        }

        return $seen;
    }));

    expect($seen[0])->toBe('TLSv1.3')
        ->and($seen[1] ?? '')->toContain('127.0.0.1')->toContain('pass the host name to TlsClient');
})->with(Backends::runners());

it('verifies nothing when made with insecure()', function (Closure $run): void {
    $version = $run(static fn(): ?string => Scope::open(static function (Scope $scope): ?string {
        $certificate = Certificates::issue(['localhost']);
        [$client] = Tls::pair($scope, ['local_cert' => $certificate->both]);
        $client->secure(TlsClient::insecure('other.test'), timeout: 1);

        return $client->tls?->version;
    }));

    expect($version)->toBe('TLSv1.3');
})->with(Backends::runners());

it('trusts the CAs in a directory given as caPath', function (Closure $run): void {
    $version = $run(static fn(): ?string => Scope::open(static function (Scope $scope): ?string {
        $certificate = Certificates::issue(['localhost']);
        $directory = sys_get_temp_dir() . '/psr-async-ca-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $hashed = $directory . '/' . openssl_x509_parse((string) file_get_contents($certificate->chain))['hash'] . '.0';
        copy($certificate->chain, $hashed);

        try {
            [$client] = Tls::pair($scope, ['local_cert' => $certificate->both]);
            $client->secure(new TlsClient('localhost', caPath: $directory), timeout: 1);

            return $client->tls?->version;
        } finally {
            unlink($hashed);
            rmdir($directory);
        }
    }));

    expect($version)->toBe('TLSv1.3');
})->with(Backends::runners());

it('secures a connection outside a runtime', function (): void {
    $certificate = Certificates::issue(['localhost']);
    $script = sprintf(<<<'PHP'
        $server = stream_socket_server('tls://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => %s]]));
        fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
        fflush(STDOUT);
        $client = stream_socket_accept($server, 5);
        fwrite($client, 'secured');
        fread($client, 1);
        PHP, var_export($certificate->both, true));
    $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($process)->toBeResource();
    $address = trim((string) fgets($pipes[1]));

    $client = Tcp::connect('127.0.0.1', (int) substr((string) strrchr($address, ':'), 1), timeout: 2);
    $client->secure(new TlsClient('localhost', caFile: $certificate->both), timeout: 2);
    $seen = [$client->tls?->version, $client->read(timeout: 2)];
    $client->close();
    proc_close($process);

    expect($seen)->toBe(['TLSv1.3', 'secured']);
});

it('sends the name as SNI', function (Closure $run): void {
    $version = $run(static fn(): ?string => Scope::open(static function (Scope $scope): ?string {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        [$client] = Tls::pair($scope, ['local_cert' => $a->both, 'SNI_server_certs' => ['b.test' => $b->both]]);
        $client->secure(new TlsClient('b.test', caFile: $b->both), timeout: 1);

        return $client->tls?->version;
    }));

    expect($version)->toBe('TLSv1.3');
})->with(Backends::runners());

it('offers its protocols, and reports the one the server chose or none', function (Closure $run): void {
    $chosen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        $chosen = [];

        foreach ([['alpn_protocols' => 'h2,http/1.1'], []] as $server) {
            [$client] = Tls::pair($scope, ['local_cert' => $certificate->both] + $server);
            $client->secure(new TlsClient('localhost', ['http/1.1', 'h2'], $certificate->both), timeout: 1);
            $chosen[] = $client->tls?->alpn;
        }

        return $chosen;
    }));

    expect($chosen)->toBe(['h2', null]);
})->with(Backends::runners());

it('uses TLS 1.2 only with an AEAD suite, and nothing older', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        $tls = new TlsClient('localhost', caFile: $certificate->both);
        $seen = [];

        foreach ([[[], STREAM_CRYPTO_METHOD_TLSv1_2_SERVER], [['ciphers' => 'ECDHE-ECDSA-AES128-SHA'], STREAM_CRYPTO_METHOD_TLSv1_2_SERVER], [[], STREAM_CRYPTO_METHOD_TLSv1_1_SERVER]] as [$server, $methods]) {
            [$client] = Tls::pair($scope, ['local_cert' => $certificate->both] + $server, $methods);

            try {
                $client->secure($tls, timeout: 1);
                $seen[] = [$client->tls?->version, preg_match('/GCM|CHACHA20/', (string) $client->tls?->cipher)];
            } catch (TlsFailed) {
                $seen[] = 'failed';
            }
        }

        return $seen;
    }));

    expect($seen)->toBe([['TLSv1.2', 1], 'failed', 'failed']);
})->with(Backends::runners());

it('connects with legacy to a TLS 1.2 server that offers only one older suite, and fails without it, naming legacy', function (Closure $run, string $suite, bool $rsa): void {
    [$served, $strict, $legacy] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($suite, $rsa): array {
        $certificate = Certificates::issue(['localhost'], rsa: $rsa);
        $server = ['local_cert' => $certificate->both, 'ciphers' => $suite, 'dh_param' => Certificates::dhParameters()];

        if (!Tls::serves($scope, $server, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER)) {
            return [false, null, null];
        }

        [$client] = Tls::pair($scope, $server, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);

        try {
            $client->secure(new TlsClient('localhost', caFile: $certificate->both), timeout: 1);
            $strict = $client->tls;
        } catch (TlsFailed $failed) {
            $strict = $failed;
        }

        [$legacy] = Tls::pair($scope, $server, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);
        $legacy->secure(new TlsClient('localhost', caFile: $certificate->both, legacy: true), timeout: 1);
        $legacy->close();

        return [true, $strict, $legacy];
    }));

    if (!$served) {
        $this->markTestSkipped(sprintf('%s cannot serve %s even to a client that offers it, so this row shows nothing of the client here', OPENSSL_VERSION_TEXT, $suite));
    }

    expect($strict)->toBeInstanceOf(TlsFailed::class)
        ->and($strict->legacy)->toBeTrue()
        ->and($strict->getMessage())->toContain('legacy: true')->toContain('ended it with a handshake_failure alert, so it may offer only older TLS 1.2 suites')
        ->and($strict->reason)->toContain('alert handshake failure')->not->toContain('certificate')
        ->and([$legacy->tls?->version, $legacy->tls?->cipher])->toBe(['TLSv1.2', $suite]);
})->with(Backends::runners())->with([
    'ECDHE with AES-CBC' => ['ECDHE-ECDSA-AES128-SHA', false],
    'DHE with AES-GCM' => ['DHE-RSA-AES128-GCM-SHA256', true],
    'DHE with ChaCha20-Poly1305' => ['DHE-RSA-CHACHA20-POLY1305', true],
    'RSA key exchange with AES-GCM' => ['AES128-GCM-SHA256', true],
    'RSA key exchange with AES-CBC' => ['AES128-SHA', true],
]);

it('refuses 3DES, anonymous and NULL suites and TLS 1.1 with legacy too, and then says nothing of legacy', function (Closure $run, array $offered, int $methods): void {
    [$served, $failed] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($offered, $methods): array {
        $certificate = Certificates::issue(['localhost'], rsa: true);
        $server = ['local_cert' => $certificate->both, 'dh_param' => Certificates::dhParameters()] + $offered;

        if (!Tls::serves($scope, $server, $methods)) {
            return [false, null];
        }

        [$client] = Tls::pair($scope, $server, $methods);

        try {
            $client->secure(new TlsClient('localhost', caFile: $certificate->both, legacy: true), timeout: 1);

            return [true, $client->tls];
        } catch (TlsFailed $failed) {
            return [true, $failed];
        }
    }));

    if (!$served) {
        $this->markTestSkipped(sprintf('%s cannot serve %s even to a client that offers it, so this row shows nothing of the client here', OPENSSL_VERSION_TEXT, var_export($offered['ciphers'], true)));
    }

    expect($failed)->toBeInstanceOf(TlsFailed::class)->and($failed->legacy)->toBeFalse()->and($failed->getMessage())->not->toContain('legacy');
})->with(Backends::runners())->with([
    '3DES' => [['ciphers' => 'DES-CBC3-SHA:@SECLEVEL=0'], STREAM_CRYPTO_METHOD_TLSv1_2_SERVER],
    'anonymous' => [['ciphers' => 'ADH-AES128-GCM-SHA256:@SECLEVEL=0'], STREAM_CRYPTO_METHOD_TLSv1_2_SERVER],
    'NULL' => [['ciphers' => 'NULL-SHA256:@SECLEVEL=0'], STREAM_CRYPTO_METHOD_TLSv1_2_SERVER],
    'TLS 1.1' => [['ciphers' => 'DEFAULT:@SECLEVEL=0'], STREAM_CRYPTO_METHOD_TLSv1_1_SERVER],
]);

it('does not name legacy when a strict handshake fails for another reason', function (Closure $run): void {
    $failed = $run(static fn(): ?TlsFailed => Scope::open(static function (Scope $scope): ?TlsFailed {
        $certificate = Certificates::issue(['localhost']);
        [$client] = Tls::pair($scope, ['local_cert' => $certificate->both]);

        try {
            $client->secure(new TlsClient('other.test', caFile: $certificate->both), timeout: 1);

            return null;
        } catch (TlsFailed $failed) {
            return $failed;
        }
    }));

    expect($failed)->toBeInstanceOf(TlsFailed::class)
        ->and($failed?->legacy)->toBeFalse()
        ->and($failed?->getMessage())->not->toContain('legacy');
})->with(Backends::runners());

it('leaves TLS 1.3 as it is with legacy', function (Closure $run): void {
    $versions = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        $versions = [];

        foreach ([false, true] as $legacy) {
            [$client] = Tls::pair($scope, ['local_cert' => $certificate->both]);
            $client->secure(new TlsClient('localhost', caFile: $certificate->both, legacy: $legacy), timeout: 1);
            $versions[] = $client->tls?->version;
            $client->close();
        }

        return $versions;
    }));

    expect($versions)->toBe(['TLSv1.3', 'TLSv1.3']);
})->with(Backends::runners());

it('takes legacy in insecure() too', function (): void {
    expect([TlsClient::insecure(legacy: true)->legacy, TlsClient::insecure()->legacy, new TlsClient()->legacy])->toBe([true, false, false]);
});

it('ends a handshake that was waiting when another task closes the connection', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$listener, $port] = Tls::listen();
        $client = Tcp::connect('127.0.0.1', $port, timeout: 1);
        $silent = Tls::accept($listener);
        $seen = [];
        $securing = $scope->spawn(static function () use ($client, &$seen): void {
            try {
                $client->secure(new TlsClient('localhost'), timeout: 2);
            } catch (SocketClosed $closed) {
                $seen[] = $closed::class;
            }
        });
        Task::pass();
        $client->close();
        $securing->await();
        $seen[] = Watched::count();
        $seen[] = is_resource($silent);

        return $seen;
    }));

    expect($seen)->toBe([SocketClosed::class, 0, true]);
})->with(Backends::runners());

it('ends a handshake parked in an outer runtime when a nested runtime closes the connection', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$listener, $port] = Tls::listen();
        $client = Tcp::connect('127.0.0.1', $port, timeout: 1);
        $silent = Tls::accept($listener);
        $seen = [];
        $securing = $scope->spawn(static function () use ($client, &$seen): void {
            try {
                $client->secure(new TlsClient('localhost'), timeout: 2);
            } catch (SocketClosed) {
                $seen[] = 'handshake';
            }
        });
        Task::pass();
        new Runtime()->run(static function () use ($client, &$seen): void {
            $client->close();
            $seen[] = 'closed';
        });
        $securing->await();
        $seen[] = Watched::count();
        $seen[] = is_resource($silent);

        return $seen;
    }));

    expect($seen)->toBe(['closed', 'handshake', 0, true]);
})->with(Backends::runners());

it('throws TimedOut naming the handshake, and closes', function (Closure $run): void {
    $run(static function (): void {
        [$listener, $port] = Tls::listen();
        $client = Tcp::connect('127.0.0.1', $port, timeout: 1);
        $silent = Tls::accept($listener);
        $began = hrtime(true);

        expect(static fn() => $client->secure(new TlsClient('localhost'), timeout: 0.05))->toThrow(static function (TimedOut $timedOut): void {
            expect($timedOut->operation)->toBe('handshake')->and($timedOut->seconds)->toBe(0.05);
        })
            ->and(hrtime(true) - $began)->toBeGreaterThanOrEqual(50_000_000)->toBeLessThan(1_000_000_000)
            ->and(static fn() => $client->read(timeout: 0))->toThrow(SocketClosed::class)
            ->and($silent)->toBeResource();
    });
})->with(Backends::runners());

it('throws TimedOut naming the handshake from a timeout of 0 without suspending, and closes', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$listener, $port] = Tls::listen();
        $client = Tcp::connect('127.0.0.1', $port, timeout: 1);
        $silent = Tls::accept($listener);
        $runs = 0;
        $done = false;
        $scope->spawn(static function () use (&$runs, &$done): void {
            while (!$done) {
                ++$runs;
                Task::pass();
            }
        });

        try {
            $client->secure(new TlsClient('localhost'), timeout: 0);
            $seen = ['secured'];
        } catch (TimedOut $timedOut) {
            $seen = [$timedOut->operation, $timedOut->seconds];
        }

        $seen[] = $runs;
        $done = true;

        try {
            $client->read(timeout: 0);
        } catch (SocketClosed) {
            $seen[] = 'closed';
        }

        $seen[] = is_resource($silent);

        return $seen;
    }));

    expect($seen)->toBe(['handshake', 0.0, 0, 'closed', true]);
})->with(Backends::runners());

it('throws TlsFailed, never ConnectionLost, when the server resets the connection during the handshake, and closes', function (Closure $run, bool $connecting): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($connecting): array {
        [$listener, $port] = Tls::listen();
        $resetting = $scope->spawn(static function () use ($listener): bool {
            $stream = Tls::accept($listener);

            return $stream !== false && Io::readable($stream, 1) && fclose($stream);
        });
        $client = null;
        $failed = null;

        try {
            if ($connecting) {
                Tcp::connect('127.0.0.1', $port, new TlsClient('localhost'), timeout: 1);
            } else {
                $client = Tcp::connect('127.0.0.1', $port, timeout: 1);
                $client->secure(new TlsClient('localhost'), timeout: 1);
            }
        } catch (TlsFailed $failed) {
        }

        return [$resetting->await(), $failed?->peer === "127.0.0.1:{$port}", !$client instanceof Connection || Tls::closed($client)];
    }));

    expect($seen)->toBe([true, true, true]);
})->with(Backends::runners())->with(['through secure()' => [false], 'through Tcp::connect()' => [true]]);

it('closes the connection when a handshake is cancelled', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$listener, $port] = Tls::listen();
        $client = Tcp::connect('127.0.0.1', $port, timeout: 1);
        $silent = Tls::accept($listener);
        $securing = $scope->spawn(static fn() => $client->secure(new TlsClient('localhost'), timeout: 2));
        Task::pass();
        $securing->cancel();
        $seen = [];

        try {
            $securing->await();
        } catch (Cancelled) {
            $seen[] = 'cancelled';
        }

        try {
            $client->read(timeout: 0);
        } catch (SocketClosed) {
            $seen[] = 'closed';
        }

        $seen[] = is_resource($silent);

        return $seen;
    }));

    expect($seen)->toBe(['cancelled', 'closed', true]);
})->with(Backends::runners());

it('bounds the connect and the handshake by one timeout', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$listener, $port] = Tls::listen();
        $silent = $scope->spawn(static fn(): mixed => Tls::accept($listener));
        $began = hrtime(true);

        try {
            Tcp::connect('127.0.0.1', $port, new TlsClient('localhost'), timeout: 0.05);
            $seen = ['connected'];
        } catch (TimedOut $timedOut) {
            $seen = [$timedOut->operation, $timedOut->seconds];
        }

        $seen[] = hrtime(true) - $began < 500_000_000;
        $server = $silent->await();
        expect($server)->toBeResource();
        $until = hrtime(true) + 1_000_000_000;

        while (!feof($server) && hrtime(true) < $until && Io::readable($server, 1)) {
            fread($server, 65_536);
        }

        $seen[] = feof($server);

        return $seen;
    }));

    expect($seen)->toBe(['handshake', 0.05, true, true]);
})->with(Backends::runners());

it('handshakes on the winner only', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        [$listener, $port] = Tls::listen();
        $serving = $scope->spawn(static function () use ($listener, $certificate): bool {
            $stream = Tls::accept($listener);

            return $stream !== false && Tls::serve($stream, ['local_cert' => $certificate->both]);
        });
        $client = Tcp::connect(['192.0.2.1', '127.0.0.1'], $port, new TlsClient('localhost', caFile: $certificate->both), timeout: 1);
        $operations = Loop::strand()?->loop->operations();
        $seen = [$client->tls?->version, $serving->await(), $operations instanceof ScriptedOperations ? $operations->dialled : null];
        $client->close();

        return $seen;
    }));

    expect($seen)->toBe(['TLSv1.3', true, ['192.0.2.1', '127.0.0.1']]);
})->with(Scripted::runners(['192.0.2.1' => Scripted::refuses('Connection refused')]));

it('says which extension is missing, and leaves the connection open', function (Closure $run): void {
    $seen = $run(static function (): array {
        Extensions::$hidden = ['openssl'];
        $listener = Tcp::listen('127.0.0.1', 0);
        $a = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $b = $listener->accept(timeout: 1);
        $listener->close();

        try {
            $a->secure(new TlsClient('localhost'), timeout: 1);
            $seen = ['secured'];
        } catch (MissingExtension $missing) {
            $seen = [$missing->extension, str_contains($missing->getMessage(), 'ext-openssl')];
        }

        $a->write('open');
        $seen[] = $b?->read(timeout: 1);

        return $seen;
    });

    expect($seen)->toBe(['openssl', true, 'open']);
})->with(Backends::runners());

it('refuses to secure twice, and to secure a Loopback end, and leaves both open', function (Closure $run): void {
    $run(static fn() => Scope::open(static function (Scope $scope): void {
        $certificate = Certificates::issue(['localhost']);
        $tls = new TlsClient('localhost', caFile: $certificate->both);
        [$client, $serving] = Tls::pair($scope, ['local_cert' => $certificate->both]);
        $client->secure($tls, timeout: 1);
        $server = $serving->await();
        [$a, $b] = Loopback::pair();

        expect(static fn() => $client->secure($tls, timeout: 1))->toThrow(static function (InvalidOption $error): void {
            expect($error->option)->toBe('tls');
        })
            ->and(static fn() => $a->secure($tls, timeout: 1))->toThrow(static function (InvalidOption $error): void {
                expect($error->option)->toBe('tls');
            });

        $a->write('open');
        $client->write('open');
        expect($b->read())->toBe('open')->and($server)->toBeResource();
        $client->close();
    }));
})->with(Backends::runners());

it('refuses a Loopback end outside a runtime too', function (): void {
    [$a] = Loopback::pair();

    expect(static fn() => $a->secure(new TlsClient('localhost')))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('tls');
    });
});

it('refuses TLS on a connection that is not TCP before it touches the stream, and leaves it open', function (Closure $run): void {
    [$seen, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): array {
        $seen = [];
        [$raw, $other] = Pairs::sockets();
        $a = Sockets::adopt($raw);
        $b = Sockets::adopt($other);
        $path = Carriers::path();
        $listener = Unix::listen($path);
        $c = Unix::connect($path, timeout: 1);
        $d = $listener->accept(timeout: 1);
        $listener->close();

        foreach ([[$a, $b], [$c, $d], [$d, $c]] as [$near, $far]) {
            try {
                $near->secure(new TlsClient('localhost'), timeout: 1);
                $seen[] = 'secured';
            } catch (InvalidOption $error) {
                $seen[] = [$error->option, str_contains($error->getMessage(), 'TCP')];
            }

            $near->write('open');
            $seen[] = $far?->read(timeout: 1);
        }

        $seen[] = stream_context_get_options($raw);

        return $seen;
    }));

    expect($seen)->toBe([['tls', true], 'open', ['tls', true], 'open', ['tls', true], 'open', []])->and($warnings)->toBe([]);
})->with(Backends::runners());

it('refuses a verifying client with no name on a TCP connection whose peer has no address', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$listener, $port] = Tls::listen();
        $near = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1, STREAM_CLIENT_CONNECT, stream_context_create());
        $far = Tls::accept($listener);
        expect($near)->not->toBeFalse()->and($far)->not->toBeFalse();
        fwrite($near, 'never read');
        expect(Sockets::arrived($far, 'never read'))->toBeTrue();
        fclose($far);
        $until = hrtime(true) + 1_000_000_000;

        while (stream_socket_get_name($near, true) !== false && hrtime(true) < $until) {
            Task::sleep(0.001);
        }

        $client = Sockets::adopt($near);

        try {
            $client->secure(new TlsClient(), timeout: 1);
        } catch (InvalidOption $error) {
            return [$client->remote, $error->option];
        }

        return [$client->remote, 'secured'];
    });

    expect($seen)->toBe(['', 'name']);
})->with(Backends::runners());

it('sends close_notify when it closes, and does not wait', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, $serving] = Tls::pair($scope, ['local_cert' => $certificate->both]);
        $client->secure(new TlsClient('localhost', caFile: $certificate->both), timeout: 1);
        $server = $serving->await();
        expect($server)->toBeResource();
        $client->write(str_repeat('x', 100_000));
        $began = hrtime(true);
        $client->close();
        $elapsed = hrtime(true) - $began;
        $received = 0;
        $warnings = [];
        $until = hrtime(true) + 2_000_000_000;

        while (hrtime(true) < $until && Io::readable($server, 1)) {
            set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            });

            try {
                $bytes = fread($server, 65_536);
            } finally {
                restore_error_handler();
            }

            $received += strlen((string) $bytes);

            if ($bytes === '' && stream_get_meta_data($server)['eof']) {
                break;
            }
        }

        return [$elapsed < 200_000_000, $received, stream_get_meta_data($server)['eof'], $warnings];
    }));

    expect($seen)->toBe([true, 100_000, true, []]);
})->with(Backends::runners());

it('refuses a name that is an IP address or not a host name', function (string $name): void {
    expect(static fn() => new TlsClient($name))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('name');
    });
})->with(['127.0.0.1', '::1', '', 'a b', 'host:443', 'a/b', str_repeat('a', 254)]);

it('says to leave an IP address out of the name', function (): void {
    expect(static fn() => TlsClient::insecure('127.0.0.1'))->toThrow(InvalidOption::class, 'leave it out');
});

it('takes a host name of up to 253 bytes', function (): void {
    expect(new TlsClient(str_repeat('a', 253))->name)->toBe(str_repeat('a', 253))
        ->and(new TlsClient('_srv.example-1.test')->verify)->toBeTrue()
        ->and(TlsClient::insecure('example.test', ['h2'])->verify)->toBeFalse()
        ->and(TlsClient::insecure()->alpn)->toBe([]);
});

it('refuses a protocol with a comma, an empty one, one over 255 bytes, or one that is not a string', function (mixed $protocol): void {
    expect(static fn() => new TlsClient('localhost', [$protocol]))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('alpn');
    });
})->with(['h2,http/1.1', '', str_repeat('a', 256), 2]);

it('refuses a protocol with a NUL byte, where PHP would end the list it offers, and shows the name escaped', function (): void {
    expect(static fn() => new TlsClient('localhost', ["zz\0junk", 'http/1.1']))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('alpn')
            ->and($error->reason)->toContain('with no comma or NUL byte')->toContain("not 'zz\\x00junk'")
            ->and($error->getMessage())->not->toContain("\0");
    });
});

it('takes every other byte in a protocol name, and shows a name it refuses for another reason escaped too', function (): void {
    expect(new TlsClient('localhost', ["\x0a\x0a", "\xff\x01 h2"])->alpn)->toBe(["\x0a\x0a", "\xff\x01 h2"])
        ->and(static fn() => new TlsClient('localhost', ["h2,\x1b[31m"]))->toThrow(static function (InvalidOption $error): void {
            expect($error->reason)->toContain("not 'h2,\\x1b[31m'");
        })
        ->and(static fn() => new TlsClient('localhost', [2]))->toThrow(InvalidOption::class, 'not 2.');
});

it('refuses a CA file or a CA directory that does not exist', function (): void {
    expect(static fn() => new TlsClient('localhost', caFile: '/nonexistent/ca.pem'))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('caFile');
    })
        ->and(static fn() => new TlsClient('localhost', caPath: '/nonexistent'))->toThrow(static function (InvalidOption $error): void {
            expect($error->option)->toBe('caPath');
        })
        ->and(new TlsClient('localhost', caPath: sys_get_temp_dir())->caPath)->toBe(sys_get_temp_dir());
});

it('describes what a handshake agreed', function (): void {
    $info = new TlsInfo('TLSv1.3', 'TLS_AES_256_GCM_SHA384', 'h2');

    expect([$info->version, $info->cipher, $info->alpn])->toBe(['TLSv1.3', 'TLS_AES_256_GCM_SHA384', 'h2']);
});

it('reads its own options at every step of its handshake, whatever a connection accepted beside it set', function (Closure $run, bool $insecureFirst): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($insecureFirst): array {
        $certificate = Certificates::issue(['localhost']);
        $ssl = ['local_cert' => $certificate->both];
        $listener = Tcp::listen('127.0.0.1', 0);
        [$verifying, $verifyingServer] = Tls::behind($listener);
        [$insecure, $insecureServer] = Tls::behind($listener);
        $listener->close();
        $attempts = [
            'verifying' => [$verifying, new TlsClient('other.test'), $verifyingServer],
            'insecure' => [$insecure, TlsClient::insecure(), $insecureServer],
        ];
        [$first, $second] = $insecureFirst ? ['insecure', 'verifying'] : ['verifying', 'insecure'];
        $seen = [];
        $secure = static function (string $which) use ($attempts, &$seen): void {
            [$connection, $tls] = $attempts[$which];

            try {
                $connection->secure($tls, timeout: 2);
                $seen[$which] = $connection->tls?->version;
            } catch (TlsFailed) {
                $seen[$which] = 'failed';
            }
        };
        $waiting = $scope->spawn(static fn() => $secure($first));
        Task::pass();
        $scope->spawn(static fn(): bool => Tls::serve($attempts[$second][2], $ssl));
        $secure($second);
        $scope->spawn(static fn(): bool => Tls::serve($attempts[$first][2], $ssl));
        $waiting->await();
        ksort($seen);

        return $seen;
    }));

    expect($seen)->toBe(['insecure' => 'TLSv1.3', 'verifying' => 'failed']);
})->with(Backends::runners())->with(['the verifying one waits' => [false], 'the insecure one waits' => [true]]);

it('states every option it sets, so none is left from what the stream carried before', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        [$listener, $port] = Tls::listen();
        $near = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['peer_name' => 'stale.test', 'SNI_enabled' => true, 'verify_peer' => true]]));
        $far = Tls::accept($listener);
        expect($near)->not->toBeFalse()->and($far)->not->toBeFalse();
        $client = Sockets::adopt($near);
        $serving = $scope->spawn(static fn(): bool => Tls::serve($far, ['local_cert' => $certificate->both]));
        $client->secure(TlsClient::insecure(), timeout: 1);
        $serving->await();
        $ssl = stream_context_get_options($near)['ssl'];
        $client->close();

        return [$ssl['peer_name'], $ssl['SNI_enabled'], $ssl['verify_peer'], $ssl['verify_peer_name']];
    }));

    expect($seen)->toBe(['127.0.0.1', false, false, false]);
})->with(Backends::runners());

it('refuses to secure an accepted connection that would inherit a setting a sibling made, and leaves it open', function (Closure $run, Closure $firstClient, Closure $secondClient, string $key, string $remedy): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($firstClient, $secondClient, $key, $remedy): array {
        $certificate = Certificates::issue(['localhost']);
        $listener = Tcp::listen('127.0.0.1', 0);
        [$first, $firstServer] = Tls::behind($listener);
        [$second, $secondServer] = Tls::behind($listener);
        $listener->close();
        $serving = $scope->spawn(static fn(): bool => Tls::serve($firstServer, ['local_cert' => $certificate->both]));
        $first->secure($firstClient($certificate->both), timeout: 1);
        $serving->await();
        $seen = [$first->tls?->version];

        try {
            $second->secure($secondClient($certificate->both), timeout: 1);
            $seen[] = 'secured';
        } catch (InvalidOption $error) {
            $message = $error->getMessage();
            $seen[] = [$error->option, str_contains($message, $key), str_contains($message, $remedy), str_contains($message, 'listener of its own')];
        }

        $seen[] = Io::readable($secondServer, 0.05) ? (string) fread($secondServer, 65_536) : 'nothing sent';
        $second->write('plain', timeout: 1);
        $seen[] = Io::readable($secondServer, 1) ? fread($secondServer, 5) : 'nothing arrived';
        fwrite($secondServer, 'back');
        $seen[] = $second->read(timeout: 1);
        $first->close();
        $second->close();

        return $seen;
    }));

    expect($seen)->toBe(['TLSv1.3', ['tls', true, true, true], 'nothing sent', 'plain', 'back']);
})->with(Backends::runners())->with([
    'a CA file' => [
        static fn(string $ca): TlsClient => new TlsClient('localhost', caFile: $ca),
        static fn(string $ca): TlsClient => new TlsClient('localhost'),
        'cafile',
        'caFile',
    ],
    'ALPN protocols' => [
        static fn(string $ca): TlsClient => new TlsClient('localhost', ['h2'], caFile: $ca),
        static fn(string $ca): TlsClient => new TlsClient('localhost', caFile: $ca),
        'alpn_protocols',
        'alpn',
    ],
]);

it('gives each connection it connects TLS settings of its own', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        $ssl = ['local_cert' => $certificate->both];
        [$first, $firstServing] = Tls::pair($scope, $ssl);
        $first->secure(new TlsClient('localhost', ['h2'], caFile: $certificate->both), timeout: 1);
        $firstServing->await();
        $seen = [$first->tls?->version];
        [$second, $secondServing] = Tls::pair($scope, $ssl);

        try {
            $second->secure(new TlsClient('localhost'), timeout: 1);
            $seen[] = 'secured';
        } catch (TlsFailed $failed) {
            $seen[] = str_contains($failed->getMessage(), 'certificate verify failed');
        }

        $secondServing->await();
        $first->close();

        return $seen;
    }));

    expect($seen)->toBe(['TLSv1.3', true]);
})->with(Backends::runners());

it('verifies each connection accepted from one listener against its own name and CA file only', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        $seen = [];

        foreach (['own' => [$a, $b], 'swapped' => [$b, $a]] as $round => [$forA, $forB]) {
            $listener = Tcp::listen('127.0.0.1', 0);
            [$first, $firstServer] = Tls::behind($listener);
            [$second, $secondServer] = Tls::behind($listener);
            $listener->close();
            $outcome = static function (Connection $connection, TlsClient $tls): string {
                try {
                    $connection->secure($tls, timeout: 2);

                    return (string) $connection->tls?->version;
                } catch (TlsFailed) {
                    return 'failed';
                }
            };
            $waiting = $scope->spawn(static fn(): string => $outcome($first, new TlsClient('a.test', caFile: $a->both)));
            Task::pass();
            $scope->spawn(static fn(): bool => Tls::serve($secondServer, ['local_cert' => $forB->both]));
            $later = $outcome($second, new TlsClient('b.test', caFile: $b->both));
            $scope->spawn(static fn(): bool => Tls::serve($firstServer, ['local_cert' => $forA->both]));
            $seen[$round] = [$waiting->await(), $later];
        }

        return $seen;
    }));

    expect($seen)->toBe(['own' => ['TLSv1.3', 'TLSv1.3'], 'swapped' => ['failed', 'failed']]);
})->with(Backends::runners());

it('cuts a TLS write short when OpenSSL took a record and the write then timed out or was cancelled', function (Closure $run, string $ending): void {
    [$seen, $warnings] = Handled::warnings(static fn(): mixed => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ending): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $writes = 0;
        $writing = $scope->spawn(static function () use ($client, $ending, &$writes): string {
            try {
                for (;;) {
                    $client->write(str_repeat('y', 1_000), timeout: $ending === 'timed out' ? 0.6 : 5);
                    ++$writes;
                }
            } catch (TimedOut $timedOut) {
                return $timedOut->operation;
            } catch (Cancelled) {
                return 'cancelled';
            }
        });
        $attempt = static function (string $bytes, float $timeout) use ($client): array|string {
            try {
                $client->write($bytes, timeout: $timeout);

                return 'written';
            } catch (ConnectionLost $lost) {
                return [$lost->cut, str_contains($lost->getMessage(), 'bad length')];
            }
        };

        for ($round = 0; $round < 20; ++$round) {
            Tls::stuck($writes);
            $queued = $scope->spawn(static fn(): array|string => $attempt('queued', 10));
            Task::pass();

            if ($ending === 'cancelled') {
                $writing->cancel();
            }

            $behind = $queued->await();

            if ($behind !== 'written') {
                break;
            }
        }

        $seen = ['first' => $writing->await(), 'queued' => $behind, 'later' => $attempt('later', 1)];
        fwrite($far, 'after');
        $seen['read'] = $client->read(timeout: 1);
        $client->close();

        return $seen;
    })));

    expect($seen)->toBe([
        'first' => $ending === 'timed out' ? 'write' : 'cancelled',
        'queued' => [true, false],
        'later' => [true, false],
        'read' => 'after',
    ])->and($warnings)->toBe([]);
})->with(Backends::runners())->with(['timed out', 'cancelled']);

it('finishes the record OpenSSL was holding when the caller offers the remainder again, each byte once', function (Closure $run): void {
    $bytes = implode('', array_map(static fn(int $count): string => pack('N', $count), range(0, 1_048_575)));
    [$received, $zeros] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($bytes): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $reading = $scope->spawn(static function () use ($far, $bytes): string {
            $received = '';
            $until = hrtime(true) + 10_000_000_000;

            while (strlen($received) < strlen($bytes) + 3 && hrtime(true) < $until) {
                $received .= (string) @fread($far, 65_536);
                Task::sleep(0.001);
            }

            return $received;
        });
        $offset = 0;
        $zeros = 0;

        while ($offset < strlen($bytes)) {
            $taken = $client->writeSome(substr($bytes, $offset), timeout: 0);

            if ($taken === 0) {
                ++$zeros;
                Task::sleep(0.001);
            }

            $offset += $taken;
        }

        $client->write('end', timeout: 5);
        $received = $reading->await();
        $client->close();

        return [$received, $zeros];
    }));

    expect($zeros)->toBeGreaterThan(0)->and($received)->toBe($bytes . 'end');
})->with(Backends::runners());

it('never cuts a TLS connection when writeSome times out after OpenSSL took a record', function (Closure $run): void {
    $bytes = implode('', array_map(static fn(int $count): string => pack('N', $count), range(0, 2_097_151)));
    [$thrown, $counted, $received] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($bytes): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $counted = 0;

        do {
            $taken = $client->writeSome(substr($bytes, $counted), timeout: 0.05);
            $counted += $taken;
        } while ($taken > 0);

        $reading = $scope->spawn(static function () use ($far, $bytes): string {
            $received = '';
            $until = hrtime(true) + 10_000_000_000;

            while (strlen($received) < strlen($bytes) + 3 && hrtime(true) < $until) {
                $received .= (string) @fread($far, 65_536);
                Task::sleep(0.001);
            }

            return $received;
        });
        $thrown = null;

        try {
            $client->write(substr($bytes, $counted) . 'end', timeout: 10);
        } catch (Throwable $failed) {
            $thrown = $failed;
        }

        $received = $reading->await();
        $client->close();

        return [$thrown, $counted, $received];
    }));

    expect($thrown)->toBeNull()
        ->and($counted)->toBeGreaterThan(0)->toBeLessThan(strlen($bytes))
        ->and($received)->toBe($bytes . 'end');
})->with(Backends::runners());

it('lets no byte leave that a count does not name when the writer keeps only the owed bytes after every short count and replaces the rest, while the peer reads in small uneven steps from 16 KiB socket buffers', function (Closure $run, string $via): void {
    if (!extension_loaded('sockets')) {
        $this->markTestSkipped('ext-sockets is not loaded, so the socket buffers cannot be made small');
    }

    [$checked, $mismatch, $shorts, $left] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($via): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both], buffers: 16384);
        $random = new Random\Randomizer(new Random\Engine\Mt19937(20_261_230));
        $stamp = 0;
        $fresh = static function (int $length) use (&$stamp): string {
            $bytes = '';

            while (strlen($bytes) < $length) {
                $bytes .= sprintf('%07d|', $stamp++);
            }

            return substr($bytes, 0, $length);
        };
        $expected = '';
        $checked = 0;
        $mismatch = null;
        $done = false;
        $reader = $scope->spawn(static function () use ($far, $random, &$expected, &$checked, &$mismatch, &$done): void {
            $until = hrtime(true) + 30_000_000_000;

            while ((!$done || $expected !== '') && hrtime(true) < $until) {
                $bytes = (string) @fread($far, $random->getInt(1, 12_000));
                $length = strlen($bytes);

                if ($length > 0) {
                    if ($mismatch === null && strncmp($bytes, $expected, $length) !== 0) {
                        $mismatch = $checked + strspn($bytes ^ substr($expected, 0, $length), "\0");
                    }

                    $expected = substr($expected, $length);
                    $checked += $length;
                }

                Task::pass();
            }
        });
        $offer = $fresh(65_536);
        $shorts = 0;

        while ($shorts < 600) {
            $taken = $client->writeSome($offer, timeout: 0);
            $expected .= substr($offer, 0, $taken);

            if ($taken === strlen($offer)) {
                $offer = $fresh($random->getInt(32_768, 98_304));

                continue;
            }

            ++$shorts;
            $kept = substr($offer, $taken, 16_384);

            if ($via === 'write' && $shorts % 2 === 0) {
                $whole = $kept . $fresh($random->getInt(32_768, 98_304));
                $expected .= $whole;
                $client->write($whole, timeout: 10);
                $offer = $fresh($random->getInt(32_768, 98_304));
            } else {
                $offer = $kept . $fresh($random->getInt(32_768, 98_304));
            }

            Task::pass();
        }

        $expected .= $offer;
        $client->write($offer, timeout: 10);
        $done = true;
        $reader->await();
        $client->close();

        return [$checked, $mismatch, $shorts, strlen($expected)];
    }));

    expect($mismatch)->toBeNull()->and($shorts)->toBe(600)->and($checked)->toBeGreaterThan(0)->and($left)->toBe(0);
})->with(Backends::runners())->with(['writeSome', 'write']);

it('delivers each byte once and in order when a writeSome() that waits for a slowly reading peer on 16 KiB socket buffers ends by its timeout or its cancellation and the caller offers the remainder until done', function (Closure $run, string $ending): void {
    if (!extension_loaded('sockets')) {
        $this->markTestSkipped('ext-sockets is not loaded, so the socket buffers cannot be made small');
    }

    $bytes = implode('', array_map(static fn(int $count): string => pack('N', $count), range(0, 131_071)));
    [$thrown, $received, $ended] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($bytes, $ending): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both], buffers: 16384);
        $random = new Random\Randomizer(new Random\Engine\Mt19937(20_261_231));
        $received = '';
        $stop = false;
        $reader = $scope->spawn(static function () use ($far, $random, $bytes, &$received, &$stop): void {
            $until = hrtime(true) + 30_000_000_000;

            while (!$stop && strlen($received) < strlen($bytes) && hrtime(true) < $until) {
                $received .= (string) @fread($far, $random->getInt(1, 3_000));
                Task::sleep(0.002);
            }
        });
        $offset = 0;
        $ended = 0;
        $thrown = null;

        try {
            if ($ending === 'timeout') {
                while ($offset < strlen($bytes)) {
                    $taken = $client->writeSome(substr($bytes, $offset), timeout: 0.003);
                    $offset += $taken;
                    $ended += $taken === 0 ? 1 : 0;
                }
            } else {
                while ($offset < strlen($bytes)) {
                    $writer = $scope->spawn(static function () use ($client, $bytes, &$offset): void {
                        while ($offset < strlen($bytes)) {
                            $offset += $client->writeSome(substr($bytes, $offset));
                        }
                    });
                    Task::sleep(0.003);
                    $writer->cancel();

                    try {
                        $writer->await();
                    } catch (Cancelled) {
                        ++$ended;
                    }
                }
            }
        } catch (Throwable $thrown) {
            $stop = true;
        }

        $reader->await();
        $client->close();

        return [$thrown, $received, $ended];
    }));

    expect($thrown)->toBeNull()
        ->and($ended)->toBeGreaterThan(0)
        ->and(strlen($received))->toBe(strlen($bytes))
        ->and($received === $bytes)->toBeTrue();
})->with(Backends::runners())->with(['timeout', 'cancel']);

it('delivers on close the bytes counted and at most the owed bytes after them, never anything else', function (Closure $run): void {
    $bytes = implode('', array_map(static fn(int $count): string => pack('N', $count), range(0, 2_097_151)));
    [$counted, $received] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($bytes): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $counted = 0;

        do {
            $taken = $client->writeSome(substr($bytes, $counted), timeout: 0);
            $counted += $taken;
        } while ($taken > 0);

        $client->close();
        $received = '';
        $until = hrtime(true) + 5_000_000_000;

        while (hrtime(true) < $until) {
            $read = @fread($far, 65_536);

            if ($read === false || ($read === '' && feof($far))) {
                break;
            }

            $received .= $read;

            if ($read === '') {
                Task::sleep(0.001);
            }
        }

        return [$counted, $received];
    }));

    expect($counted)->toBeGreaterThan(0)->toBeLessThan(strlen($bytes))
        ->and(str_starts_with($bytes, $received))->toBeTrue()
        ->and(strlen($received))->toBeGreaterThanOrEqual($counted)->toBeLessThanOrEqual($counted + 16_384);
})->with(Backends::runners());

it('paces a secured write that moves nothing although its socket is reported writable, as when OpenSSL waits to read from a peer that renegotiates and withholds its answer: it pauses 1 ms and then twice as long before each write, never more than 50 ms, until the timeout, and is cut', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $asked = Writability::$asked;
        Writability::$pauses = [];
        $began = hrtime(true);

        try {
            $client->write(str_repeat('y', 33_554_432), timeout: 1);
            $ended = 'written';
        } catch (TimedOut $timedOut) {
            $ended = $timedOut->operation;
        }

        $waited = hrtime(true) - $began;
        $asked = Writability::$asked - $asked;
        $pauses = Writability::$pauses;

        try {
            $client->write('z', timeout: 0.05);
            $later = 'written';
        } catch (ConnectionLost $lost) {
            $later = $lost->cut;
        }

        $client->close();
        fclose($far);
        $runs = \count(array_keys($pauses, 1, true));
        $strays = array_filter(array_slice($pauses, 0, -1), static fn(int $pause, int $at): bool => $pause !== 1 && $pause !== min(($pauses[$at - 1] ?? 0) * 2, 50), ARRAY_FILTER_USE_BOTH);

        return [$ended, $waited >= 1_000_000_000, $waited < 3_000_000_000, $pauses[0] ?? null, \count($pauses) >= 5, $strays, $asked >= 130 && $asked <= 132 * ($runs + 1) + \count($pauses), $later];
    }, timeout: 5));

    expect($seen)->toBe(['write', true, true, 1, true, [], true, true]);
})->with(Writability::always());

it('writes again at once while fewer than 129 writes in a row move nothing on a secured socket that is writable each time, pauses from the 129th, and starts over after one look that finds it not writable', function (Closure $run, array $script, array $pauses): void {
    $seen = $run(static function () use ($script, $pauses): array {
        [$near, $far] = Pairs::sockets();
        $socket = new StreamOperations()->adopt($near);
        $socket->tls = new TlsInfo('TLSv1.3', 'TLS_AES_128_GCM_SHA256', null);
        $client = new Connection($socket);
        $asked = Writability::$asked;
        Writability::$script = $script;

        try {
            $client->write(str_repeat('y', 33_554_432), timeout: 0.1 + 0.1 * \count($pauses));
            $ended = 'written';
        } catch (TimedOut $timedOut) {
            $ended = $timedOut->operation;
        }

        $seen = [$ended, \count(Writability::$script), Writability::$asked - $asked, Writability::$pauses];
        $client->close();
        fclose($far);

        return $seen;
    });

    expect($seen)->toBe(['write', 0, \count($script) + 3, $pauses]);
})->with(Writability::asItsScriptSays())->with([
    '128 writes in a row' => [array_fill(0, 129, true), []],
    '130 writes in a row' => [array_fill(0, 131, true), [1, 2]],
    '130 writes in a row, a look that finds it not writable, and 130 more' => [[...array_fill(0, 131, true), false, ...array_fill(0, 131, true)], [1, 2, 1, 2]],
]);

it('ends a secured write in TimedOut when its timeout passes, without writing 128 times first, on a socket that is reported writable each time while another task keeps every turn of the loop busy, and is cut', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $busy = new Busy($scope, 20_000_000);
        $asked = Writability::$asked;
        $began = hrtime(true);

        try {
            $client->write(str_repeat('y', 33_554_432), timeout: 0.05);
            $ended = 'written';
        } catch (TimedOut $timedOut) {
            $ended = $timedOut->operation;
        }

        $waited = hrtime(true) - $began;
        $asked = Writability::$asked - $asked;
        $busy->stop();

        try {
            $client->write('z', timeout: 0.05);
            $later = 'written';
        } catch (ConnectionLost $lost) {
            $later = $lost->cut;
        }

        $client->close();
        fclose($far);

        return [$ended, $waited >= 50_000_000, $waited < 1_000_000_000, $asked < 100, $later];
    }, timeout: 5));

    expect($seen)->toBe(['write', true, true, true, true]);
})->with(Writability::always());

it('stops within a turn of the loop a secured write that is writing again without a pause: with Cancelled when its task is cancelled, with SocketClosed when another task closes the connection', function (Closure $run, bool $close, string $expected): void {
    $seen = [];

    foreach ([3, 4, 5, 6, 7] as $turns) {
        $seen[] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($turns, $close): array {
            $certificate = Certificates::issue(['localhost']);
            [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
            $asked = Writability::$asked;
            $writing = $scope->spawn(static function () use ($client): string {
                try {
                    $client->write(str_repeat('y', 33_554_432), timeout: 1);

                    return 'written';
                } catch (Throwable $thrown) {
                    return $thrown::class;
                }
            });

            for ($turn = 0; $turn < $turns; ++$turn) {
                Task::sleep(0);
            }

            $tried = Writability::$asked - $asked;

            if ($close) {
                $client->close();
            } else {
                $writing->cancel();
            }

            $ended = $writing->await();
            $asked = Writability::$asked - $asked;
            $client->close();
            fclose($far);

            return [$ended, $tried >= 2, $tried < 128, $asked - $tried <= 1];
        }, timeout: 5));
    }

    expect($seen)->toBe(array_fill(0, 5, [$expected, true, true, true]));
})->with(Writability::always())->with([
    'cancelled' => [false, Cancelled::class],
    'closed by another task' => [true, SocketClosed::class],
]);

it('ends with SocketClosed, however many turns pass before another task closes the connection, a secured write that moved nothing and looked again', function (Closure $run): void {
    $seen = [];

    foreach ([0, 1, 2, 3, 4] as $turns) {
        $seen[] = $run(static fn(): string => Scope::open(static function (Scope $scope) use ($turns): string {
            $certificate = Certificates::issue(['localhost']);
            [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
            $scope->spawn(static function () use ($client, $turns): void {
                for ($turn = 0; $turn < $turns; ++$turn) {
                    Task::sleep(0);
                }

                $client->close();
            });
            Writability::$script = [true];

            try {
                $client->write(str_repeat('y', 33_554_432), timeout: 1);

                return 'written';
            } catch (Throwable $thrown) {
                return $thrown::class;
            } finally {
                fclose($far);
            }
        }, timeout: 5));
    }

    expect($seen)->toBe(array_fill(0, 5, SocketClosed::class));
})->with(Writability::asItsScriptSays());

it('goes on with a paced secured write once it can move', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $draining = $scope->spawn(static function () use ($far): bool {
            Task::sleep(0.05);
            Tls::drain($far, 33_554_432);

            return true;
        });
        $client->write(str_repeat('y', 33_554_432), timeout: 5);
        $seen = [$draining->await()];
        $client->close();
        fclose($far);

        return $seen;
    }, timeout: 10));

    expect($seen)->toBe([true]);
})->with([...Writability::always(), ...Backends::runners()]);

it('leaves a TLS connection as it was when a write with a timeout of 0 is refused its turn', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $certificate = Certificates::issue(['localhost']);
        [$client, , $far] = Tls::adopted($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $writes = 0;
        $stop = false;
        $writing = $scope->spawn(static function () use ($client, &$writes, &$stop): void {
            while (!$stop) {
                $client->write(str_repeat('y', 1_000), timeout: 5);
                ++$writes;
            }
        });
        Tls::stuck($writes);
        $stop = true;
        $seen = [];

        try {
            $client->write('z', timeout: 0);
            $seen[] = 'written';
        } catch (TimedOut $timedOut) {
            $seen[] = $timedOut->operation;
        }

        $draining = $scope->spawn(static function () use ($far): string {
            $drained = '';
            $until = hrtime(true) + 5_000_000_000;

            while (!str_ends_with($drained, 'c') && hrtime(true) < $until && Io::readable($far, 1)) {
                $drained .= (string) fread($far, 65_536);
            }

            return $drained;
        });
        $writing->await();
        $client->write('c', timeout: 1);
        $drained = (string) $draining->await();
        $seen[] = [strlen($drained) === ($writes * 1_000) + 1, substr_count($drained, 'z'), str_ends_with($drained, 'c')];
        $client->close();

        return $seen;
    }));

    expect($seen)->toBe(['write', [true, 0, true]]);
})->with(Backends::runners());

it('fails an insecure handshake with what PHP said and no word about names', function (Closure $run): void {
    $message = $run(static fn(): string => Scope::open(static function (Scope $scope): string {
        $certificate = Certificates::issue(['localhost']);
        [$client] = Tls::pair($scope, ['local_cert' => $certificate->both], STREAM_CRYPTO_METHOD_TLSv1_1_SERVER);

        try {
            $client->secure(TlsClient::insecure(), timeout: 1);
        } catch (TlsFailed $failed) {
            return $failed->getMessage();
        }

        return 'secured';
    }));

    expect($message)->toContain('TLS handshake')->not->toContain('had to');
})->with(Backends::runners());

it('cuts what it quotes of a refusal, however long a peer\'s certificate makes it', function (Closure $run): void {
    $message = $run(static fn(): string => Scope::open(static function (Scope $scope): string {
        $certificate = Certificates::named(str_repeat("a\n", 5_000));
        [$client] = Tls::pair($scope, ['local_cert' => $certificate->both]);

        try {
            $client->secure(new TlsClient('a.test', caFile: $certificate->chain), timeout: 1);
        } catch (TlsFailed $failed) {
            return $failed->getMessage();
        }

        return 'secured';
    }));

    expect($message)->toContain('Peer certificate CN=`a\x0aa\x0a')->toContain('…; the certificate had to be valid for a.test')
        ->and(strlen($message))->toBeLessThan(3_000)
        ->and(preg_match('/[^\x20-\x7e]/', str_replace('…', '', $message)))->toBe(0);
})->with(Backends::runners());

it('escapes what the peer sent when it quotes a refusal, such as a common name with control bytes', function (Closure $run): void {
    $run(static fn() => Scope::open(static function (Scope $scope): void {
        $config = (string) tempnam(sys_get_temp_dir(), 'cnf');
        file_put_contents($config, "[req]\ndistinguished_name = names\n[names]\n");
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => $config]);
        $request = openssl_csr_new(['commonName' => "evil\nname\x1b[31m"], $key, ['config' => $config, 'digest_alg' => 'sha384']);
        $signed = $request === false || $key === false ? false : openssl_csr_sign($request, null, $key, 1, ['config' => $config, 'digest_alg' => 'sha384'], 7);
        $both = (string) tempnam(sys_get_temp_dir(), 'pem');
        $pem = '';
        $private = '';

        if ($signed !== false && $key !== false) {
            openssl_x509_export($signed, $pem);
            openssl_pkey_export($key, $private, null, ['config' => $config]);
        }

        file_put_contents($both, $pem . $private);
        unlink($config);

        try {
            [$client] = Tls::pair($scope, ['local_cert' => $both]);

            expect(static fn() => $client->secure(new TlsClient('a.test', caFile: $both), timeout: 1))->toThrow(static function (TlsFailed $failed): void {
                expect($failed->getMessage())->toContain('CN=`evil\\x0aname\\x1b[31m\'')
                    ->and(preg_match('/[^\x20-\x7e]/', $failed->getMessage()))->toBe(0);
            });
        } finally {
            unlink($both);
        }
    }));
})->with(Backends::runners());
