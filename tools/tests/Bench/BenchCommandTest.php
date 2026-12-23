<?php

declare(strict_types=1);

/**
 * @return array{int, string, string}
 */
function runBench(string $xml, string ...$options): array
{
    $report = tempnam(sys_get_temp_dir(), 'bench');
    file_put_contents($report, $xml);
    [$status, $stdout, $stderr] = runBenchCommand('compare', $report, ...$options);
    unlink($report);

    return [$status, $stdout, $stderr];
}

/**
 * @return array{int, string, string}
 */
function runBenchCommand(string ...$arguments): array
{
    $process = proc_open([PHP_BINARY, __DIR__ . '/../../bin/bench', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    $status = proc_close($process);

    return [$status, $stdout, $stderr];
}

function benchSubject(string $class, string $name, string ...$times): string
{
    $variants = '';

    foreach ($times as $set => $time) {
        $variants .= "<variant><parameter-set name=\"{$set}\"/><iteration time-avg=\"{$time}\"/></variant>";
    }

    return "<benchmark class=\"{$class}\"><subject name=\"{$name}\">{$variants}</subject></benchmark>";
}

function benchXml(string ...$subjects): string
{
    return '<phpbench><suite>' . implode('', $subjects) . '</suite></phpbench>';
}

it('prints its usage and exits 2 without a command and a report', function (array $arguments): void {
    [$status, $stdout, $stderr] = runBenchCommand(...$arguments);

    expect($status)->toBe(2)
        ->and($stdout)->toBe('')
        ->and($stderr)->toBe('Usage: tools/bin/bench compare <phpbench-xml> [--limit=1.10] [--http3=gated|reported]' . PHP_EOL);
})->with([
    'nothing' => [[]],
    'no report' => [['compare']],
    'another command' => [['run', 'report.xml']],
    'an unknown HTTP/3 mode' => [['compare', 'report.xml', '--http3=sometimes']],
]);

it('exits 2 when the report cannot be read', function (): void {
    [$status, , $stderr] = runBenchCommand('compare', '/nonexistent/bench.xml');

    expect($status)->toBe(2)
        ->and($stderr)->toBe('Cannot read /nonexistent/bench.xml. Run composer bench to create it.' . PHP_EOL);
});

it('exits 2 when a subject has none of the reported baselines', function (): void {
    [$status, $stdout, $stderr] = runBench(benchXml(
        benchSubject('\\X\\MessageBench', 'benchA', ...['psr-components' => '1', 'nyholm' => '1']),
        benchSubject('\\X\\TypoBench', 'benchB', ...['psr-components' => '1', 'nyhom' => '1']),
    ));

    expect($status)->toBe(2)
        ->and($stderr)->toBe('TypoBench::benchB has no "nyholm", "monolog", "symfony", "guzzle", or "relay" results.' . PHP_EOL)
        ->and($stdout)->not->toContain('within');
});

it('fails a gated benchmark that has none of its competitors', function (): void {
    [$status, $stdout, $stderr] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\HttpMessage\\MessageBench', 'benchA', ...['psr-components' => '1', 'nyholm' => '1']),
        benchSubject('\\PsrComponents\\Benchmarks\\Cache\\CacheBench', 'benchMemoryHit', ...['psr-components' => '1', 'monolog' => '1']),
        benchSubject('\\PsrComponents\\Benchmarks\\HttpHandlers\\PipelineBench', 'benchHandle', ...['psr-components' => '1', 'symfony' => '1']),
    ));

    expect($status)->toBe(1)
        ->and($stderr)->toBe('')
        ->and($stdout)->not->toContain('reported, not gated')
        ->and($stdout)->toEndWith(
            'Cache\\CacheBench::benchMemoryHit has no "symfony" results; a gated subject needs "psr-components" and "symfony" results.' . PHP_EOL
            . 'HttpHandlers\\PipelineBench::benchHandle has no "relay" or "stratigility" results; a gated subject needs "psr-components" and "relay" or "stratigility" results.' . PHP_EOL,
        );
});

it('fails a gated benchmark that has no psr-components result', function (): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\Log\\LoggerBench', 'benchLine', ...['monolog' => '1']),
    ));

    expect($status)->toBe(1)
        ->and($stdout)->toEndWith('Log\\LoggerBench::benchLine has no "psr-components" results; a gated subject needs "psr-components" and "monolog" results.' . PHP_EOL);
});

it('gates nothing and says so when the report has no benchmarks in a gated namespace', function (): void {
    [$status, $stdout, $stderr] = runBench(benchXml(
        benchSubject('\\X\\MessageBench', 'benchA', ...['psr-components' => '3', 'nyholm' => '1']),
    ));

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($stdout)->toEndWith('  nyholm             1.000μs  1.00x' . PHP_EOL . 'The report has no benchmarks in a gated namespace, so nothing is gated.' . PHP_EOL)
        ->and($stdout)->not->toContain('within');
});

it('gates each benchmark namespace against the fastest of its competitors', function (string $namespace, array $competitors, string $fastest, string $ours, int $expected): void {
    $times = ['psr-components' => $ours, 'psr-components-lazy' => '9'];

    foreach ($competitors as $competitor) {
        $times[$competitor] = $competitor === $fastest ? '1' : '3';
    }

    [$status, $stdout, $stderr] = runBench(benchXml(benchSubject("\\PsrComponents\\Benchmarks\\{$namespace}\\SomeBench", 'benchSomething', ...$times)));

    expect($status)->toBe($expected)
        ->and($stderr)->toBe('')
        ->and($stdout)->not->toContain('nothing is gated');

    if ($expected === 1) {
        expect($stdout)->toEndWith("{$namespace}\\SomeBench::benchSomething: psr-components takes {$ours}x {$fastest}'s time (limit 1.10x)." . PHP_EOL)
            ->and($stdout)->not->toContain('within');
    } else {
        expect($stdout)->toEndWith('psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL);
    }
})->with(function (): iterable {
    $gates = [
        'HttpMessage' => ['nyholm', 'guzzle'],
        'HttpFactory' => ['nyholm', 'guzzle'],
        'Cache' => ['symfony'],
        'SimpleCache' => ['symfony'],
        'EventDispatcher' => ['symfony'],
        'Log' => ['monolog'],
        'HttpHandlers' => ['relay', 'stratigility'],
        'HttpClient' => ['symfony', 'guzzle'],
        'Link' => ['symfony', 'fig'],
        'Clock' => ['symfony'],
        'Container' => ['symfony', 'php-di', 'php-di-compiled', 'illuminate', 'league'],
    ];

    foreach ($gates as $namespace => $competitors) {
        foreach ($competitors as $fastest) {
            yield "{$namespace} against {$fastest}, over the limit" => [$namespace, $competitors, $fastest, '1.20', 1];
            yield "{$namespace} against {$fastest}, within the limit" => [$namespace, $competitors, $fastest, '1.05', 0];
        }
    }
});

it('applies the limit it is given', function (string $limit, int $expected): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\Log\\LoggerBench', 'benchLine', ...['psr-components' => '1.2', 'monolog' => '1']),
    ), "--limit={$limit}");

    expect($status)->toBe($expected);

    if ($expected === 1) {
        expect($stdout)->toEndWith("Log\\LoggerBench::benchLine: psr-components takes 1.20x monolog's time (limit {$limit}x)." . PHP_EOL);
    } else {
        expect($stdout)->toEndWith("psr-components is within {$limit}x of its fastest competitor on every gated benchmark." . PHP_EOL);
    }
})->with([
    'tighter' => ['1.15', 1],
    'looser' => ['1.25', 0],
]);

it('reports the benchmarks it does not gate, and says why', function (string $class, string $subject, string $competitor, string $reason): void {
    [$status, $stdout, $stderr] = runBench(benchXml(
        benchSubject("\\PsrComponents\\Benchmarks\\{$class}", $subject, ...['psr-components' => '2', $competitor => '1']),
    ));

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($stdout)->not->toContain("{$subject}: psr-components takes")
        ->and($stdout)->toEndWith(
            "{$class}::{$subject} is reported, not gated: {$reason}." . PHP_EOL
            . 'psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL,
        );
})->with([
    'APCu hit with an expiry' => ['Cache\\ApcuBench', 'benchApcuHitTtl', 'symfony', 'ApcuPool keeps the exact expiry in each APCu record and checks it on the pool\'s clock, where symfony/cache stores the bare value and leaves expiry to APCu'],
    'stream from a file' => ['HttpFactory\\FactoryBench', 'benchCreateStreamFromFile', 'nyholm', 'HttpFactory rejects a directory with one stat() before fopen(), where nyholm/psr7 opens it and fails on the first read'],
    'building links' => ['Link\\BuildBench', 'benchBuild', 'symfony', 'symfony/web-link and fig/link-util validate nothing, so building a link here includes the cost of validating it'],
    'building the graph' => ['Container\\ContainerBench', 'benchBuildGraph', 'symfony', 'Symfony and PHP-DI compile one container class for the whole app, so building the graph is reported until the plans close the gap'],
    'a request scope' => ['Container\\ContainerBench', 'benchRequestScope', 'symfony', 'Symfony and PHP-DI build a non-shared service on each call with no scope, where psr-components opens a scope and keeps the service for its lifetime'],
    'fake now' => ['Clock\\ClockBench', 'benchFakeNow', 'symfony', 'FakeClock and MockClock are test doubles, so their speed matters only in tests'],
    'fake sleep' => ['Clock\\ClockBench', 'benchFakeSleep', 'symfony', 'FakeClock and MockClock are test doubles, so their speed matters only in tests'],
    'fake advance' => ['Clock\\ClockBench', 'benchFakeAdvance', 'symfony', 'FakeClock and MockClock are test doubles, so their speed matters only in tests'],
    'sleeping zero seconds' => ['Clock\\ClockBench', 'benchSleepZero', 'symfony', 'both clocks return in about 27 ns, too close to the timer\'s resolution for a stable ratio'],
]);

it('keeps its columns apart when an implementation has a long name', function (): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\HttpClient\\Http3Bench', 'benchSmallGetH3', ...['psr-components-php' => '2', 'symfony' => '1']),
    ), '--http3=reported');

    expect($status)->toBe(0)
        ->and($stdout)->toContain('HttpClient\\Http3Bench::benchSmallGetH3' . PHP_EOL . '  psr-components-php     2.000μs  2.00x' . PHP_EOL . '  symfony                1.000μs  1.00x' . PHP_EOL);
});

it('gates the other benchmarks of a class that has a reported one', function (string $ours, int $expected): void {
    [$status, $stdout, $stderr] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\HttpFactory\\FactoryBench', 'benchCreateRequest', ...['psr-components' => $ours, 'nyholm' => '1', 'guzzle' => '3']),
        benchSubject('\\PsrComponents\\Benchmarks\\HttpFactory\\FactoryBench', 'benchCreateStreamFromFile', ...['psr-components' => '1.3', 'nyholm' => '1', 'guzzle' => '2']),
        benchSubject('\\PsrComponents\\Benchmarks\\Clock\\ClockBench', 'benchFakeSleep', ...['psr-components' => '2', 'symfony' => '1']),
        benchSubject('\\PsrComponents\\Benchmarks\\Clock\\ClockBench', 'benchNow', ...['psr-components' => '1', 'symfony' => '1']),
    ));

    expect($status)->toBe($expected)
        ->and($stderr)->toBe('')
        ->and($stdout)->toContain('HttpFactory\\FactoryBench::benchCreateStreamFromFile is reported, not gated: ')
        ->and($stdout)->toContain('Clock\\ClockBench::benchFakeSleep is reported, not gated: ')
        ->and($stdout)->toContain('Clock\\ClockBench::benchFakeSleep' . PHP_EOL . '  psr-components     2.000μs  2.00x' . PHP_EOL)
        ->and($stdout)->not->toContain('benchCreateStreamFromFile: psr-components takes')
        ->and($stdout)->not->toContain('benchFakeSleep: psr-components takes');

    if ($expected === 1) {
        expect($stdout)->toEndWith("HttpFactory\\FactoryBench::benchCreateRequest: psr-components takes 1.20x nyholm's time (limit 1.10x)." . PHP_EOL);
    } else {
        expect($stdout)->toEndWith('psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL);
    }
})->with([
    'over the limit' => ['1.2', 1],
    'within the limit' => ['1.05', 0],
]);

it('gates HTTP/3 with the extension and reports it without', function (string $subject, string $competitor): void {
    $xml = benchXml(benchSubject('\\PsrComponents\\Benchmarks\\HttpClient\\Http3Bench', $subject, ...['psr-components' => '1.20', 'guzzle' => $competitor === 'guzzle' ? '1' : '2', 'symfony' => $competitor === 'symfony' ? '1' : '2']));

    [$gatedStatus, $gated, $gatedErrors] = runBench($xml, '--http3=gated');
    [$reportedStatus, $reported, $reportedErrors] = runBench($xml, '--http3=reported');

    expect($gatedStatus)->toBe(1)
        ->and($gatedErrors)->toBe('')
        ->and($gated)->not->toContain('reported, not gated')
        ->and($gated)->toEndWith("HttpClient\\Http3Bench::{$subject}: psr-components takes 1.20x {$competitor}'s time (limit 1.10x)." . PHP_EOL)
        ->and($reportedStatus)->toBe(0)
        ->and($reportedErrors)->toBe('')
        ->and($reported)->not->toContain("{$subject}: psr-components takes")
        ->and($reported)->toEndWith(
            "HttpClient\\Http3Bench::{$subject} is reported, not gated: HTTP/3 is gated with the psr_http extension loaded; this run used the PHP transport." . PHP_EOL
            . 'psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL,
        );
})->with([
    'a small HTTP/3 GET' => ['benchSmallGetH3', 'symfony'],
    'a 1 MiB HTTP/3 GET' => ['benchGet1mH3', 'guzzle'],
    'twenty HTTP/3 GETs at once' => ['benchConcurrent20H3', 'symfony'],
]);

it('gates HTTP/3 by default exactly when the psr_http extension is loaded', function (): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\HttpClient\\Http3Bench', 'benchGet1mH3', ...['psr-components' => '1.20', 'guzzle' => '1', 'symfony' => '2']),
    ));

    $loaded = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('echo extension_loaded("psr_http") ? "yes" : "no";'))) === 'yes';

    expect($status)->toBe($loaded ? 1 : 0)
        ->and(str_contains($stdout, 'is reported, not gated: HTTP/3 is gated with the psr_http extension loaded'))->toBe(!$loaded);
});
