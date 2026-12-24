<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Composer\Autoload\ClassLoader;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
use PsrComponents\Http\Client\Internal\TlsContext;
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
        $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => [
            'local_cert' => $case['chainFile'],
            'local_pk' => $case['keyFile'],
            'verify_peer' => false,
            'security_level' => 0,
        ]]));
        $name = $server === false ? false : stream_socket_get_name($server, false);

        if ($server === false || $name === false) {
            throw new RuntimeException('The parity test server did not start: ' . $message);
        }

        $options = TlsContext::options($case['tls'], trim($case['host'], '[]'));
        $client = stream_socket_client('tcp://' . $name, $code, $message, 5, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $options]));
        $peer = stream_socket_accept($server, 5);

        if ($client === false || $peer === false) {
            throw new RuntimeException('The parity test client did not connect: ' . $message);
        }

        stream_set_blocking($client, false);
        stream_set_blocking($peer, false);
        $accepted = 0;
        $served = 0;
        $reason = '';

        for ($attempt = 0; $attempt < 5_000 && $accepted === 0; ++$attempt) {
            [$accepted, $warning] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($client, true, (int) $options['crypto_method']));
            $reason = $warning ?? $reason;

            if ($served === 0) {
                [$served] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER));
            }

            usleep(100);
        }

        fclose($client);
        fclose($peer);
        fclose($server);
        OpenSslErrors::drain();

        return [$accepted === true, $accepted === true ? 'accepted' : $reason];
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
