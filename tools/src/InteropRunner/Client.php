<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use Closure;
use InvalidArgumentException;
use LogicException;
use PsrComponents\Async\Runtime;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Dial;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Resolvers;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Uri;
use RuntimeException;
use SplFileObject;

final readonly class Client
{
    public const int SUCCEEDED = 0;

    public const int FAILED = 1;

    public const int UNSUPPORTED = 127;

    private const float TIMEOUT_SECONDS = 300.0;

    private const int HTTPS_PORT = 443;

    private const string UNFINISHED = 'the download never finished';

    private const string EXTENSION_TESTCASE = 'http3';

    /** @param Closure(string): void $log */
    public function __construct(private Closure $log, private float $timeout = self::TIMEOUT_SECONDS, private ?int $extension = null, private ?ResolverInterface $resolver = null) {}

    /** @param array<string, string> $environment */
    public function run(array $environment): int
    {
        $testcase = $environment['TESTCASE'] ?? '';

        if ($this->extension !== null && $testcase !== self::EXTENSION_TESTCASE) {
            ($this->log)('the extension image runs only the http3 case');

            return self::UNSUPPORTED;
        }

        $plan = Plan::for($testcase);

        if (!$plan instanceof Plan) {
            ($this->log)('unsupported test case ' . $testcase);

            return self::UNSUPPORTED;
        }

        try {
            $connections = self::connections($environment['REQUESTS'] ?? '', rtrim($environment['DOWNLOADS'] ?? '/downloads', '/'), $plan->perConnection);
        } catch (InvalidArgumentException $error) {
            ($this->log)('invalid URL in REQUESTS: ' . $error->getMessage());

            return self::FAILED;
        }

        try {
            $keyLog = $this->extension !== null || ($environment['SSLKEYLOGFILE'] ?? '') === '' ? null : new SplFileObject($environment['SSLKEYLOGFILE'], 'ab');
        } catch (RuntimeException|LogicException $error) {
            ($this->log)('cannot open SSLKEYLOGFILE ' . $environment['SSLKEYLOGFILE'] . ': ' . $error->getMessage());

            return self::FAILED;
        }

        $interop = $plan->interop($keyLog instanceof SplFileObject ? static function (string $line) use ($keyLog): void {
            $keyLog->fwrite($line);
            $keyLog->fflush();
        } : null);

        $succeeded = new Runtime()->run(function () use ($connections, $plan, $interop): bool {
            $succeeded = true;

            foreach ($connections as $connection) {
                if (!$this->fetch($plan, $interop, ...$connection)) {
                    $succeeded = false;
                }
            }

            return $succeeded;
        });

        return $succeeded ? self::SUCCEEDED : self::FAILED;
    }

    /** @return list<array{string, int, list<array{string, string, string}>}> */
    private static function connections(string $requests, string $downloads, bool $perConnection): array
    {
        $connections = [];

        $parts = preg_split('/\s+/', trim($requests), -1, PREG_SPLIT_NO_EMPTY);
        $urls = $parts === false ? [] : array_values(array_unique($parts));

        foreach ($urls as $index => $url) {
            $uri = new Uri($url);
            $host = $uri->getHost();

            if ($host === '') {
                throw new InvalidArgumentException(\sprintf('"%s" has no host; give each request as an absolute https URL.', $url));
            }

            $port = $uri->getPort() ?? self::HTTPS_PORT;
            $path = $uri->getPath() === '' ? '/' : $uri->getPath();
            $key = $perConnection ? (string) $index : $host . ':' . $port;
            $connections[$key] ??= [$host, $port, []];
            $connections[$key][2][] = [$url, $path, $downloads . $path];
        }

        return array_values($connections);
    }

    /** @param list<array{string, string, string}> $files */
    private function fetch(Plan $plan, Interop $interop, string $host, int $port, array $files): bool
    {
        $succeeded = true;
        $unsettled = array_fill_keys(array_column($files, 0), true);
        $settle = function (string $url, ?string $error) use (&$succeeded, &$unsettled): void {
            unset($unsettled[$url]);
            $succeeded = $succeeded && $error === null;
            ($this->log)($url . ': ' . ($error === null ? 'downloaded' : 'failed: ' . $error));
        };
        $deadline = Deadline::in($this->timeout);
        $quic = null;
        $reason = self::UNFINISHED;

        try {
            $address = Dial::to(new Uri('https://' . $host . ':' . $port . '/'), $this->timeout, $deadline)->addresses($this->resolver ?? Resolvers::shared())[0];
            $quic = $this->extension === null
                ? PhpQuicConnection::connect($address, $host, $port, Tls::insecure(), [$plan->alpn], null, $plan->h3() ? ErrorCode::describe(...) : null, $interop)
                : Engine::connect($this->extension, $address, $host, $port, Tls::insecure(), [$plan->alpn], ErrorCode::describe(...));
            Driver::until($quic, $quic->established(...), $deadline);

            if ($plan->h3()) {
                H3::download($quic, $host . ':' . $port, $files, $deadline, $settle);
            } else {
                Hq::download($quic, $files, $deadline, $settle);
            }
        } catch (Failure $failure) {
            $reason = $failure->getMessage();
        } finally {
            if ($quic instanceof QuicConnection) {
                $quic->close($plan->h3() ? ErrorCode::NoError->value : 0);
            }
        }

        foreach (array_keys($unsettled) as $url) {
            $settle($url, $reason);
        }

        return $succeeded;
    }
}
