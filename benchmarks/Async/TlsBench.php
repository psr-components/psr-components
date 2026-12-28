<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Amp\Socket\BindContext;
use Amp\Socket\Certificate;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\ServerTlsContext;
use Amp\Socket\Socket;
use Closure;
use Generator;
use InvalidArgumentException;
use OpenSSLCertificateSigningRequest;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Net\Certificate as PsrCertificate;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsServer;
use PsrComponents\Async\Scope;
use React\Async;
use React\Promise\Deferred;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use React\Socket\SocketServer;
use RuntimeException;
use Throwable;

use function Amp\async;
use function Amp\Socket\connectTls;
use function Amp\Socket\listen;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
#[ParamProviders('implementations')]
final class TlsBench
{
    private const string NAME = 'localhost';

    private string $name = '';

    private string $certificate = '';

    private string $key = '';

    /** @var list<Closure(): void> */
    private array $closers = [];

    private Connection $psrClient;

    private Connection $psrServer;

    private Socket $amphpClient;

    private Socket $amphpServer;

    private ConnectionInterface $reactClient;

    private ConnectionInterface $reactServer;

    public int $received = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'amphp' => ['name' => 'amphp'];
        yield 'react' => ['name' => 'react'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];
        [$this->certificate, $this->key] = self::certificate();

        match ($this->name) {
            'psr-components' => $this->psrConnection(),
            'amphp' => $this->amphpConnection(),
            'react' => $this->reactConnection(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    public function tearDown(): void
    {
        foreach (array_reverse($this->closers) as $close) {
            $close();
        }

        $this->closers = [];
        unlink($this->certificate);
        unlink($this->key);
    }

    #[Revs(10)]
    #[Iterations(10)]
    public function benchEcho1000(): void
    {
        $this->received = match ($this->name) {
            'psr-components' => Echoes::psrComponents($this->psrClient, $this->psrServer),
            'amphp' => Echoes::amphp($this->amphpClient, $this->amphpServer),
            'react' => Echoes::react($this->reactClient, $this->reactServer),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private function psrConnection(): void
    {
        $listener = Tcp::listen('127.0.0.1', 0);
        $this->psrClient = $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 5);
        $this->closers[] = $client->close(...);
        $this->psrServer = $server = $listener->accept(timeout: 5) ?? throw new RuntimeException('The psr-components listener accepted nothing within 5 seconds.');
        $this->closers[] = $server->close(...);
        $listener->close();
        $tls = new TlsServer(new PsrCertificate($this->certificate, $this->key));
        $trusted = new TlsClient(self::NAME, caFile: $this->certificate);
        Scope::open(static function (Scope $scope) use ($client, $server, $tls, $trusted): void {
            $scope->spawn(static fn() => $server->secure($tls, timeout: 5));
            $client->secure($trusted, timeout: 5);
        });
    }

    private function amphpConnection(): void
    {
        $server = new ServerTlsContext()->withDefaultCertificate(new Certificate($this->certificate, $this->key))->withMinimumVersion(ServerTlsContext::TLSv1_3);
        $listener = listen('127.0.0.1:0', new BindContext()->withTcpNoDelay()->withTlsContext($server));
        $client = new ClientTlsContext(self::NAME)->withCaFile($this->certificate)->withMinimumVersion(ClientTlsContext::TLSv1_3);
        $accepting = async(static function () use ($listener): Socket {
            $accepted = $listener->accept() ?? throw new RuntimeException('The AMPHP listener closed before it accepted.');
            $accepted->setupTls();

            return $accepted;
        });
        $this->amphpClient = $connected = connectTls($listener->getAddress()->toString(), new ConnectContext()->withTcpNoDelay()->withTlsContext($client));
        $this->closers[] = $connected->close(...);
        $this->amphpServer = $accepted = self::socket($accepting->await());
        $this->closers[] = $accepted->close(...);
        $listener->close();
    }

    private function reactConnection(): void
    {
        $listener = new SocketServer('tls://127.0.0.1:0', [
            'tcp' => ['tcp_nodelay' => true],
            'tls' => ['local_cert' => $this->certificate, 'local_pk' => $this->key, 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_3_SERVER],
        ]);
        $connector = new Connector([
            'tcp' => ['tcp_nodelay' => true],
            'tls' => ['cafile' => $this->certificate, 'peer_name' => self::NAME, 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT],
            'dns' => false,
        ]);
        /** @var Deferred<ConnectionInterface> $accepted */
        $accepted = new Deferred();
        $listener->on('connection', static function (ConnectionInterface $connection) use ($accepted): void {
            $accepted->resolve($connection);
        });
        $listener->on('error', static function (Throwable $error) use ($accepted): void {
            $accepted->reject($error);
        });
        $address = $listener->getAddress() ?? throw new RuntimeException('The ReactPHP listener has no address.');
        $this->reactClient = $client = Async\await($connector->connect($address));
        $this->closers[] = $client->close(...);
        $this->reactServer = $server = Async\await($accepted->promise());
        $this->closers[] = $server->close(...);
        $listener->close();
    }

    /** @return array{string, string} */
    private static function certificate(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);

        if ($key === false) {
            throw self::failure('make a key');
        }

        $signer = $key;
        $request = openssl_csr_new(['commonName' => self::NAME], $signer, ['digest_alg' => 'sha384']);

        if (!$request instanceof OpenSSLCertificateSigningRequest) {
            throw self::failure('make a certificate request');
        }

        $certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha384']);
        $certificatePath = tempnam(sys_get_temp_dir(), 'psr-bench-certificate-');
        $keyPath = tempnam(sys_get_temp_dir(), 'psr-bench-key-');

        if ($certificate === false || $certificatePath === false || $keyPath === false || !openssl_x509_export_to_file($certificate, $certificatePath) || !openssl_pkey_export_to_file($key, $keyPath)) {
            throw self::failure('make a certificate');
        }

        return [$certificatePath, $keyPath];
    }

    private static function failure(string $what): RuntimeException
    {
        $reason = openssl_error_string();

        return new RuntimeException($reason === false ? "Cannot {$what}." : "Cannot {$what}: {$reason}");
    }

    private static function socket(mixed $socket): Socket
    {
        return $socket instanceof Socket ? $socket : throw new RuntimeException('AMPHP connected something other than a socket.');
    }
}
