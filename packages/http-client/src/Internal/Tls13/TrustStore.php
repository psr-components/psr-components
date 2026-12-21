<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class TrustStore
{
    /** @return array{files: list<string>, dirs: list<string>}|null */
    public static function for(Tls $tls): ?array
    {
        if ($tls->caFile !== null && !is_file($tls->caFile)) {
            throw self::unusable('caFile', $tls->caFile, is_dir($tls->caFile) ? 'is now a directory, not a file' : 'no longer exists', 'a PEM file of trusted certificates');
        }

        if ($tls->caPath !== null && !is_dir($tls->caPath)) {
            throw self::unusable('caPath', $tls->caPath, file_exists($tls->caPath) ? 'is now a file, not a directory' : 'no longer exists', 'a directory of trusted certificates');
        }

        $file = $tls->caFile ?? self::setting('openssl.cafile');
        $directories = $tls->caPath ?? self::setting('openssl.capath');

        if ($file === null && $directories === null) {
            $locations = openssl_get_cert_locations();
            $file = self::environment(self::location($locations, 'default_cert_file_env')) ?? self::location($locations, 'default_cert_file');
            $directories = self::environment(self::location($locations, 'default_cert_dir_env')) ?? self::location($locations, 'default_cert_dir');
        }

        $files = $file !== null && is_file($file) ? [$file] : [];
        $dirs = array_values(array_filter(explode(PATH_SEPARATOR, $directories ?? ''), is_dir(...)));

        return $files === [] && $dirs === [] ? null : ['files' => $files, 'dirs' => $dirs];
    }

    private static function unusable(string $option, string $path, string $problem, string $what): HandshakeFailure
    {
        return new HandshakeFailure(Alert::UnknownCa, sprintf('the %s option points to %s, which %s, so the server certificate cannot be checked. Pass the path of %s', $option, $path, $problem, $what));
    }

    private static function setting(string $name): ?string
    {
        $value = \ini_get($name);

        return $value === false || $value === '' ? null : $value;
    }

    /** @param array<array-key, mixed> $locations */
    private static function location(array $locations, string $key): string
    {
        return isset($locations[$key]) && \is_string($locations[$key]) ? $locations[$key] : '';
    }

    private static function environment(string $name): ?string
    {
        $value = $name === '' ? false : getenv($name);

        return $value === false ? null : $value;
    }
}
