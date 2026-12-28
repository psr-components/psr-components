<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use OpenSSLCertificateSigningRequest;
use RuntimeException;

final class Pairs
{
    /** @return array{resource, resource} */
    public static function sockets(): array
    {
        $pair = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new RuntimeException('stream_socket_pair() failed.');
        }

        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);

        return [$pair[0], $pair[1]];
    }

    /** @return array{resource, resource} */
    public static function tcp(): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create());
        $address = $listener === false ? false : stream_socket_get_name($listener, false);

        if ($listener === false || $address === false) {
            throw new RuntimeException("Cannot listen on 127.0.0.1: {$message}");
        }

        $near = stream_socket_client("tcp://{$address}", $code, $message, 5, STREAM_CLIENT_CONNECT, stream_context_create());
        $far = stream_socket_accept($listener, 5);
        fclose($listener);

        if ($near === false || $far === false) {
            throw new RuntimeException("Cannot connect to {$address}: {$message}");
        }

        stream_set_blocking($near, false);
        stream_set_blocking($far, false);

        return [$near, $far];
    }

    /** @return array{resource, resource} */
    public static function tls(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'psr-async-tls-');

        if ($path === false || file_put_contents($path, self::certificate()) === false) {
            throw new RuntimeException('Cannot write the certificate.');
        }

        try {
            $listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $path]]));
            $address = $listener === false ? false : stream_socket_get_name($listener, false);

            if ($listener === false || $address === false) {
                throw new RuntimeException("Cannot listen on 127.0.0.1: {$message}");
            }

            $client = stream_socket_client("tcp://{$address}", $code, $message, 5, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['cafile' => $path, 'capath' => '', 'peer_name' => 'localhost']]));
            $server = stream_socket_accept($listener, 5);
            fclose($listener);

            if ($client === false || $server === false) {
                throw new RuntimeException("Cannot connect to {$address}: {$message}");
            }

            stream_set_blocking($client, false);
            stream_set_blocking($server, false);
            $clientDone = $serverDone = false;
            $deadline = hrtime(true) + 5_000_000_000;

            while (!$clientDone || !$serverDone) {
                $clientDone = $clientDone || self::handshake($client, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                $serverDone = $serverDone || self::handshake($server, STREAM_CRYPTO_METHOD_TLS_SERVER);

                if (hrtime(true) > $deadline) {
                    throw new RuntimeException('The TLS handshake did not finish in 5 seconds.');
                }
            }

            return [$client, $server];
        } finally {
            unlink($path);
        }
    }

    /** @param resource $stream */
    public static function fill(mixed $stream): void
    {
        $chunk = str_repeat('x', 65_536);

        while ((int) @fwrite($stream, $chunk) > 0);
    }

    /** @param resource $stream */
    public static function inKernel(mixed $stream): bool
    {
        return @stream_socket_recvfrom($stream, stream_get_meta_data($stream)['unread_bytes'] + 1, STREAM_PEEK) !== false;
    }

    /** @param resource $stream */
    public static function drain(mixed $stream): void
    {
        while (!in_array(fread($stream, 65_536), ['', false], true));
    }

    /** @param resource $stream */
    public static function send(mixed $stream, string $bytes): void
    {
        $deadline = hrtime(true) + 5_000_000_000;

        while ($bytes !== '') {
            $written = fwrite($stream, $bytes);

            if ($written === false || hrtime(true) > $deadline) {
                throw new RuntimeException('Cannot write to the stream.');
            }

            $bytes = substr($bytes, $written);
        }
    }

    /** @param resource $stream */
    public static function receive(mixed $stream, int $length): string
    {
        $deadline = hrtime(true) + 5_000_000_000;
        $bytes = '';

        while (strlen($bytes) < $length) {
            $read = fread($stream, $length - strlen($bytes));

            if ($read === false || hrtime(true) > $deadline) {
                throw new RuntimeException('Cannot read from the stream.');
            }

            $bytes .= $read;
        }

        return $bytes;
    }

    private static function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);

        if ($key === false) {
            throw new RuntimeException('Cannot make a key: ' . openssl_error_string());
        }

        $request = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha384']);

        if (!$request instanceof OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('Cannot make a certificate request: ' . openssl_error_string());
        }

        $certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha384']);

        if ($certificate === false || !openssl_x509_export($certificate, $pem) || !openssl_pkey_export($key, $private)) {
            throw new RuntimeException('Cannot make a certificate: ' . openssl_error_string());
        }

        return $pem . $private;
    }

    /** @param resource $stream */
    private static function handshake(mixed $stream, int $method): bool
    {
        $done = stream_socket_enable_crypto($stream, true, $method);

        if ($done === false) {
            throw new RuntimeException('The TLS handshake failed: ' . openssl_error_string());
        }

        return $done === true;
    }
}
