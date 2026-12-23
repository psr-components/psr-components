<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Tests\Support\Caddy;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Request;

require __DIR__ . '/../../vendor/autoload.php';

if (!extension_loaded('excimer')) {
    fwrite(STDERR, 'Run this with Excimer loaded: php -d extension=excimer tools/bench/profile.php' . PHP_EOL);

    exit(2);
}

const BUCKETS = [
    'Internal\\Fields' => 'PsrComponents\\Http\\Client\\Internal\\Fields\\',
    'Internal\\Qpack' => 'PsrComponents\\Http\\Client\\Internal\\Http3\\Qpack\\',
    'Internal\\Http3' => 'PsrComponents\\Http\\Client\\Internal\\Http3\\',
    'Internal\\Quic' => 'PsrComponents\\Http\\Client\\Internal\\Quic\\',
    'Internal\\Io' => 'PsrComponents\\Http\\Client\\Internal\\Io\\',
    'Http\\Message' => 'PsrComponents\\Http\\Message\\',
];

/** @param array<string, mixed> $frame */
function frameName(array $frame): string
{
    $class = is_string($frame['class'] ?? null) ? $frame['class'] . '::' : '';
    $function = is_string($frame['function'] ?? null) ? $frame['function'] : '{main}';

    return str_replace(['PsrComponents\\Http\\Client\\Internal\\', 'PsrComponents\\Http\\'], '', $class . $function);
}

/** @param list<array<string, mixed>> $trace */
function bucket(array $trace): string
{
    foreach ($trace as $frame) {
        $class = $frame['class'] ?? null;

        if (!is_string($class)) {
            continue;
        }

        if (str_starts_with($class, 'PsrComponents\\Http\\Ext\\')) {
            return 'Internal\\Quic';
        }

        foreach (BUCKETS as $name => $prefix) {
            if (str_starts_with($class, $prefix)) {
                return $name;
            }
        }

        return 'the rest';
    }

    return 'the rest';
}

/** @param list<array<string, mixed>> $trace */
function selfFrame(array $trace): string
{
    $innermost = frameName($trace[0] ?? []);

    if (is_string($trace[0]['class'] ?? null)) {
        return $innermost;
    }

    foreach ($trace as $frame) {
        if (is_string($frame['class'] ?? null)) {
            return $innermost . ' in ' . frameName($frame);
        }
    }

    return $innermost;
}

/** @return array{float, float} */
function cpu(): array
{
    $usage = getrusage();

    return [
        $usage['ru_utime.tv_sec'] * 1e6 + $usage['ru_utime.tv_usec'],
        $usage['ru_stime.tv_sec'] * 1e6 + $usage['ru_stime.tv_usec'],
    ];
}

$authority = Certificates::authority()['caFile'];
$server = Caddy::start(['small' => str_repeat('a', 1024), 'large' => str_repeat('b', 1_048_576)]);
$client = new Client(tls: new Tls(caFile: $authority), http3: Http3::Only);
$small = new Request('GET', $server->uri('/small'));
$large = new Request('GET', $server->uri('/large'));
$twenty = array_map(static fn(int $i): RequestInterface => new Request('GET', $server->uri('/small?' . $i)), range(1, 20));

$subjects = [
    '1 KiB GET' => [3_000, 'request', static fn(): string => $client->sendRequest($small)->getBody()->getContents()],
    '1 MiB GET' => [60, 'request', static fn(): string => $client->sendRequest($large)->getBody()->getContents()],
    '20 at once' => [150, 'round', static function () use ($client, $twenty): void {
        $responses = Client::concurrently($client, $twenty, limit: 20);
        $responses->throwIfAnyFailed();

        foreach ($responses->responses as $response) {
            $response->getBody()->getContents();
        }
    }],
];

printf('HTTP/3 profile on the %s transport, PHP %s, against Caddy%s', extension_loaded('psr_http') ? 'psr_http extension' : 'PHP', PHP_VERSION, PHP_EOL);

foreach ($subjects as $name => [$count, $unit, $run]) {
    for ($warmup = 0; $warmup < 10; $warmup++) {
        $run();
    }

    $profiler = new ExcimerProfiler();
    $profiler->setPeriod(0.0002);
    $profiler->setEventType(EXCIMER_CPU);
    $profiler->setMaxDepth(250);
    [$user, $kernel] = cpu();
    $started = hrtime(true);
    $profiler->start();

    for ($index = 0; $index < $count; $index++) {
        $run();
    }

    $profiler->stop();
    $wall = (hrtime(true) - $started) / 1e3;
    [$userAfter, $kernelAfter] = cpu();
    $buckets = array_fill_keys([...array_keys(BUCKETS), 'the rest'], 0);
    $frames = [];
    $samples = 0;

    foreach ($profiler->getLog() as $entry) {
        $trace = $entry->getTrace();
        $events = $entry->getEventCount();
        $buckets[bucket($trace)] += $events;
        $frame = selfFrame($trace);
        $frames[$frame] = ($frames[$frame] ?? 0) + $events;
        $samples += $events;
    }

    arsort($frames);
    printf(
        '%s== %s: %d %ss, wall %.0f us, user %.0f us, kernel %.0f us per %s, %d samples%s',
        PHP_EOL,
        $name,
        $count,
        $unit,
        $wall / $count,
        ($userAfter - $user) / $count,
        ($kernelAfter - $kernel) / $count,
        $unit,
        $samples,
        PHP_EOL,
    );

    foreach ($buckets as $bucket => $events) {
        printf('  %5.1f%%  %s%s', 100 * $events / max(1, $samples), $bucket, PHP_EOL);
    }

    echo '  largest self frames:', PHP_EOL;

    foreach (array_slice($frames, 0, 12, true) as $frame => $events) {
        printf('    %5.1f%%  %s%s', 100 * $events / max(1, $samples), $frame, PHP_EOL);
    }
}

$server->stop();
