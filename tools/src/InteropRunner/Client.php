<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use Closure;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Uri;
use SplFileObject;

final readonly class Client
{
    public const int SUCCEEDED = 0;

    public const int FAILED = 1;

    public const int UNSUPPORTED = 127;

    private const float TIMEOUT_SECONDS = 300.0;

    private const int HTTPS_PORT = 443;

    private const string UNFINISHED = 'the download never finished';

    /** @param Closure(string): void $log */
    public function __construct(private Closure $log, private float $timeout = self::TIMEOUT_SECONDS) {}

    /** @param array<string, string> $environment */
    public function run(array $environment): int
    {
        $testcase = $environment['TESTCASE'] ?? '';
        $plan = Plan::for($testcase);

        if (!$plan instanceof Plan) {
            ($this->log)('unsupported test case ' . $testcase);

            return self::UNSUPPORTED;
        }

        $keyLog = ($environment['SSLKEYLOGFILE'] ?? '') === '' ? null : new SplFileObject($environment['SSLKEYLOGFILE'], 'ab');
        $interop = $plan->interop($keyLog instanceof SplFileObject ? static function (string $line) use ($keyLog): void {
            $keyLog->fwrite($line);
            $keyLog->fflush();
        } : null);
        $connections = self::connections($environment['REQUESTS'] ?? '', rtrim($environment['DOWNLOADS'] ?? '/downloads', '/'), $plan->perConnection);
        $succeeded = new Loop()->run(fn(): bool => array_reduce($connections, fn(bool $succeeded, array $connection): bool => $this->report($this->fetch($plan, $interop, ...$connection)) && $succeeded, true));

        return $succeeded ? self::SUCCEEDED : self::FAILED;
    }

    /** @return list<array{string, int, list<array{string, string, string}>}> */
    private static function connections(string $requests, string $downloads, bool $perConnection): array
    {
        $connections = [];

        foreach (array_filter(explode(' ', $requests), static fn(string $url): bool => $url !== '') as $index => $url) {
            $uri = new Uri($url);
            $host = $uri->getHost();
            $port = $uri->getPort() ?? self::HTTPS_PORT;
            $path = $uri->getPath() === '' ? '/' : $uri->getPath();
            $key = $perConnection ? (string) $index : $host . ':' . $port;
            $connections[$key] ??= [$host, $port, []];
            $connections[$key][2][] = [$url, $path, $downloads . $path];
        }

        return array_values($connections);
    }

    /** @param array<string, ?string> $outcomes */
    private function report(array $outcomes): bool
    {
        foreach ($outcomes as $url => $error) {
            ($this->log)($url . ': ' . ($error === null ? 'downloaded' : 'failed: ' . $error));
        }

        return !\in_array(false, array_map(is_null(...), $outcomes), true);
    }

    /**
     * @param list<array{string, string, string}> $files
     * @return array<string, ?string>
     */
    private function fetch(Plan $plan, Interop $interop, string $host, int $port, array $files): array
    {
        $deadline = Deadline::in($this->timeout);
        $quic = null;

        try {
            $quic = PhpQuicConnection::connect($host, $port, Tls::insecure(), [$plan->alpn], null, $plan->alpn === Plan::H3 ? ErrorCode::describe(...) : null, $interop);
            Driver::until($quic, $quic->established(...), $deadline);

            $outcomes = $plan->alpn === Plan::H3 ? H3::download($quic, $host . ':' . $port, $files, $deadline) : Hq::download($quic, $files, $deadline);

            return array_replace(array_fill_keys(array_column($files, 0), self::UNFINISHED), $outcomes);
        } catch (Failure $failure) {
            return array_fill_keys(array_column($files, 0), $failure->getMessage());
        } finally {
            if ($quic instanceof QuicConnection) {
                $quic->close($plan->alpn === Plan::H3 ? ErrorCode::NoError->value : 0);
            }
        }
    }
}
