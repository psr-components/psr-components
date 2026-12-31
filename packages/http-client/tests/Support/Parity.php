<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Composer\Autoload\ClassLoader;
use PsrComponents\Async\Exceptions\TlsFailed;
use PsrComponents\Async\Io;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Scope;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
use PsrComponents\Http\Client\Internal\TlsClients;
use PsrComponents\Http\Client\Tls;
use ReflectionClass;
use RuntimeException;

final class Parity
{
    /**
     * @param array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: Tls, env: array<string, string>} $case
     * @return array{bool, string}
     */
    public static function validator(array $case): array
    {
        try {
            new CertificateValidator($case['tls'])->validate($case['chain'], $case['host']);

            return [true, 'accepted'];
        } catch (HandshakeFailure $failure) {
            return [false, $failure->getMessage()];
        }
    }

    /**
     * @param array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: Tls, env: array<string, string>} $case
     * @return array{bool, string}
     */
    public static function tcp(array $case): array
    {
        $bare = trim($case['host'], '[]');
        $address = inet_pton($bare) === false ? '127.0.0.1' : $bare;
        $server = stream_socket_server('tcp://' . (str_contains($address, ':') ? "[{$address}]" : $address) . ':0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => [
            'local_cert' => $case['chainFile'],
            'local_pk' => $case['keyFile'],
            'verify_peer' => false,
            'security_level' => 0,
        ]]));
        $name = $server === false ? false : stream_socket_get_name($server, false);

        if ($server === false || $name === false) {
            throw new RuntimeException('The parity test server did not start: ' . $message);
        }

        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        try {
            $client = TlsClients::of($case['tls'], $case['host'], ['http/1.1']);
        } catch (Failure $refused) {
            fclose($server);

            return [false, $refused->getMessage()];
        }

        try {
            return Scope::open(static function (Scope $scope) use ($server, $address, $port, $client): array {
                $scope->spawn(static fn() => self::serve($server));

                try {
                    Tcp::connect($address, $port, $client, timeout: 5)->close();

                    return [true, 'accepted'];
                } catch (TlsFailed $failed) {
                    return [false, $failed->reason];
                } finally {
                    $scope->cancel();
                }
            });
        } finally {
            fclose($server);
            OpenSslErrors::drain();
        }
    }

    /** @param resource $server */
    private static function serve(mixed $server): void
    {
        Io::readable($server, 5);
        $peer = stream_socket_accept($server, 0);

        if ($peer === false) {
            return;
        }

        stream_set_blocking($peer, false);

        try {
            for ($attempt = 0; $attempt < 5_000; ++$attempt) {
                [$served] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER));

                if ($served !== 0) {
                    return;
                }

                Io::readable($peer, 0.01);
            }
        } finally {
            fclose($peer);
        }
    }

    /**
     * @param array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: Tls, env: array<string, string>} $case
     * @return array{array{bool, string}, array{bool, string}}
     */
    public static function inChildProcess(array $case): array
    {
        $autoload = \dirname((string) new ReflectionClass(ClassLoader::class)->getFileName(), 2) . '/autoload.php';
        $code = 'require $argv[1]; echo json_encode(' . self::class . '::fromFiles($argv[2], $argv[3], $argv[4], $argv[5]));';
        $process = proc_open(
            [PHP_BINARY, '-d', 'openssl.cafile=', '-d', 'openssl.capath=', '-r', $code, '--', $autoload, $case['chainFile'], $case['keyFile'], (string) $case['tls']->caFile, $case['host']],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $case['env'] + getenv(),
        );

        if ($process === false) {
            throw new RuntimeException('The parity child process did not start.');
        }

        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $outcomes = json_decode($output, true);

        if (!\is_array($outcomes) || !\is_array($outcomes[0] ?? null) || !\is_array($outcomes[1] ?? null)) {
            throw new RuntimeException('The parity child process printed no outcomes: ' . $output . $errors);
        }

        return [[$outcomes[0][0] === true, (string) $outcomes[0][1]], [$outcomes[1][0] === true, (string) $outcomes[1][1]]];
    }

    /** @return array{array{bool, string}, array{bool, string}} */
    public static function fromFiles(string $chainFile, string $keyFile, string $caFile, string $host): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', (string) file_get_contents($chainFile), $matches);
        $case = [
            'chain' => array_map(static fn(string $body): string => (string) base64_decode((string) preg_replace('/\s+/', '', $body), true), $matches[1]),
            'chainFile' => $chainFile,
            'keyFile' => $keyFile,
            'host' => $host,
            'tls' => new Tls(caFile: $caFile),
            'env' => [],
        ];

        return [self::validator($case), self::tcp($case)];
    }
}
