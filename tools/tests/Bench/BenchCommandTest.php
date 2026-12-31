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
        ->and($stderr)->toBe('TypoBench::benchB has no "nyholm", "monolog", "symfony", "guzzle", "relay", "revolt", or "amphp" results.' . PHP_EOL)
        ->and($stdout)->not->toContain('within');
});

it('prints Async subjects against Revolt, or AMPHP where Revolt has none, and gates them on the fastest of the three', function (): void {
    [$status, $stdout, $stderr] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\Async\\PassBench', 'benchPass', ...['psr-components' => '1.05', 'revolt' => '2', 'amphp' => '1', 'react' => '4']),
        benchSubject('\\PsrComponents\\Benchmarks\\Async\\ChannelBench', 'benchPingPong', ...['psr-components' => '3', 'amphp' => '3']),
    ));

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($stdout)->toBe(implode(PHP_EOL, [
            'Async\\PassBench::benchPass',
            '  psr-components     1.050μs  0.53x',
            '  revolt             2.000μs  1.00x',
            '  amphp              1.000μs  0.50x',
            '  react              4.000μs  2.00x',
            'Async\\ChannelBench::benchPingPong',
            '  psr-components     3.000μs  1.00x',
            '  amphp              3.000μs  1.00x',
            'psr-components is within 1.10x of its fastest competitor on every gated benchmark.',
            '',
        ]));
});

it('fails an Async subject that has only competitor results', function (): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\Async\\PassBench', 'benchPass', ...['revolt' => '2', 'amphp' => '1', 'react' => '4']),
    ));

    expect($status)->toBe(1)
        ->and($stdout)->toEndWith('Async\\PassBench::benchPass has no "psr-components" results; a gated subject needs "psr-components" and "revolt", "amphp", or "react" results.' . PHP_EOL);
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

function benchUnnamed(string $class, string $name): string
{
    return "<benchmark class=\"{$class}\"><subject name=\"{$name}\"><variant><parameter-set name=\"\"/><iteration time-avg=\"1\"/></variant></subject></benchmark>";
}

it('fails when TcpBench ran without its subject of 1,000 connections, except on macOS, where that subject does not run', function (): void {
    [$status, $stdout, $stderr] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\Async\\TcpBench', 'benchEcho1000', ...['psr-components' => '1', 'amphp' => '1', 'react' => '1']),
        benchUnnamed('\\PsrComponents\\Benchmarks\\Async\\TcpBench', 'benchConnect1000'),
    ));
    $lost = 'Async\\TcpBench::benchConnect1000 is not in the report although other TcpBench subjects are, so the gate has nothing to check for it; only macOS may leave it out: check connectImplementations() in benchmarks/Async/TcpBench.php.' . PHP_EOL;
    $within = 'psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL;

    expect($stderr)->toBe('')
        ->and([$status, str_ends_with($stdout, $lost), str_ends_with($stdout, $within)])->toBe(PHP_OS_FAMILY === 'Darwin' ? [0, false, true] : [1, true, false]);
});

it('asks for the subject of 1,000 connections only of a report that has TcpBench, and passes one that has it', function (string ...$subjects): void {
    [$status, $stdout, $stderr] = runBench(benchXml(...$subjects));

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($stdout)->toEndWith('psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL);
})->with([
    'a report without TcpBench' => [benchSubject('\\PsrComponents\\Benchmarks\\Async\\UdpBench', 'benchEcho', ...['psr-components' => '1', 'amphp' => '1', 'react' => '1'])],
    'a report with both subjects' => [
        benchSubject('\\PsrComponents\\Benchmarks\\Async\\TcpBench', 'benchEcho1000', ...['psr-components' => '1', 'amphp' => '1', 'react' => '1']),
        benchSubject('\\PsrComponents\\Benchmarks\\Async\\TcpBench', 'benchConnect1000', ...['psr-components' => '1', 'amphp' => '1', 'react' => '1']),
    ],
]);

it('fails a subject of 1,000 connections that has no psr-components result as any gated subject', function (): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\Async\\TcpBench', 'benchEcho1000', ...['psr-components' => '1', 'amphp' => '1', 'react' => '1']),
        benchSubject('\\PsrComponents\\Benchmarks\\Async\\TcpBench', 'benchConnect1000', ...['amphp' => '1', 'react' => '1']),
    ));

    expect($status)->toBe(1)
        ->and($stdout)->toEndWith('Async\\TcpBench::benchConnect1000 has no "psr-components" results; a gated subject needs "psr-components" and "revolt", "amphp", or "react" results.' . PHP_EOL);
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
        'Async' => ['revolt', 'amphp', 'react'],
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
    'a timeout set and cleared' => ['Async\\TimerBench', 'benchTimeouts10000', 'revolt', 'ReactPHP\'s and Revolt\'s variants set and cancel a bare timer, where a scope with a timeout also builds the Scope its body receives, calls the body and tracks cancellation'],
    'a cold start' => ['Async\\ColdStartBench', 'benchColdStart', 'revolt', 'the runtime runs its main task in a Fiber, so a cold start makes three Fibers where ReactPHP\'s variant makes two, and making Fibers is most of the subject: the ratio follows what a Fiber costs on the machine'],
    'APCu hit with an expiry' => ['Cache\\ApcuBench', 'benchApcuHitTtl', 'symfony', 'ApcuPool keeps the exact expiry in each APCu record and checks it on the pool\'s clock, where symfony/cache stores the bare value and leaves expiry to APCu'],
    'stream from a file' => ['HttpFactory\\FactoryBench', 'benchCreateStreamFromFile', 'nyholm', 'HttpFactory rejects a directory with one stat() before fopen(), where nyholm/psr7 opens it and fails on the first read'],
    'building links' => ['Link\\BuildBench', 'benchBuild', 'symfony', 'symfony/web-link and fig/link-util validate nothing, so building a link here includes the cost of validating it'],
    'building the graph' => ['Container\\ContainerBench', 'benchBuildGraph', 'symfony', 'Symfony and PHP-DI compile one container class for the whole app, so building the graph is reported until the plans close the gap'],
    'a request scope' => ['Container\\ContainerBench', 'benchRequestScope', 'symfony', 'Symfony and PHP-DI build a non-shared service on each call with no scope, where psr-components opens a scope and keeps the service for its lifetime'],
    'fake now' => ['Clock\\ClockBench', 'benchFakeNow', 'symfony', 'FakeClock and MockClock are test doubles, so their speed matters only in tests'],
    'fake sleep' => ['Clock\\ClockBench', 'benchFakeSleep', 'symfony', 'FakeClock and MockClock are test doubles, so their speed matters only in tests'],
    'fake advance' => ['Clock\\ClockBench', 'benchFakeAdvance', 'symfony', 'FakeClock and MockClock are test doubles, so their speed matters only in tests'],
    'sleeping zero seconds' => ['Clock\\ClockBench', 'benchSleepZero', 'symfony', 'both clocks return in about 27 ns, too close to the timer\'s resolution for a stable ratio'],
    'a GET on a new connection' => ['HttpClient\\ClientBench', 'benchSmallGetNewConnection', 'guzzle', 'opening a connection each revolution is reported until its spread across CI\'s runners is known'],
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

function http3Xml(string $slow = '', string $ours = 'psr-components'): string
{
    $subjects = [];

    foreach (['benchSmallGetH3', 'benchGet1mH3', 'benchConcurrent20H3'] as $subject) {
        $subjects[] = benchSubject('\\PsrComponents\\Benchmarks\\HttpClient\\Http3Bench', $subject, ...[$ours => $subject === $slow ? '1.20' : '1', 'guzzle' => '1', 'symfony' => '2']);
    }

    return benchXml(...$subjects);
}

it('gates HTTP/3 with the extension and reports it without', function (string $subject): void {
    $xml = http3Xml($subject);

    [$gatedStatus, $gated, $gatedErrors] = runBench($xml, '--http3=gated');
    [$reportedStatus, $reported, $reportedErrors] = runBench($xml, '--http3=reported');

    expect($gatedStatus)->toBe(1)
        ->and($gatedErrors)->toBe('')
        ->and($gated)->not->toContain('reported, not gated')
        ->and($gated)->toEndWith("HttpClient\\Http3Bench::{$subject}: psr-components takes 1.20x guzzle's time (limit 1.10x)." . PHP_EOL)
        ->and($reportedStatus)->toBe(0)
        ->and($reportedErrors)->toBe('')
        ->and($reported)->not->toContain("{$subject}: psr-components takes")
        ->and($reported)->toContain("HttpClient\\Http3Bench::{$subject} is reported, not gated: HTTP/3 is gated with the psr_http extension loaded; this run used the PHP transport." . PHP_EOL)
        ->and($reported)->toEndWith('psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL);
})->with([
    'a small HTTP/3 GET' => ['benchSmallGetH3'],
    'a 1 MiB HTTP/3 GET' => ['benchGet1mH3'],
    'twenty HTTP/3 GETs at once' => ['benchConcurrent20H3'],
]);

it('passes an explicit HTTP/3 gate when every HTTP/3 subject is within the limit', function (): void {
    [$status, $stdout, $stderr] = runBench(http3Xml(), '--http3=gated');

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($stdout)->toEndWith('psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL);
});

it('fails an explicit HTTP/3 gate when the HTTP/3 subjects ran without the extension', function (): void {
    [$status, $stdout, $stderr] = runBench(http3Xml('', 'psr-components-php'), '--http3=gated');

    expect($status)->toBe(1)
        ->and($stderr)->toBe('')
        ->and($stdout)->not->toContain('within 1.10x')
        ->and($stdout)->not->toContain('a gated subject needs')
        ->and($stdout)->toEndWith(implode('', array_map(
            static fn(string $subject): string => "HttpClient\\Http3Bench::{$subject} has no \"psr-components\" results, so the psr_http extension was not loaded where phpbench ran; check that the benchmark image enables it (php --ri psr_http)." . PHP_EOL,
            ['benchSmallGetH3', 'benchGet1mH3', 'benchConcurrent20H3'],
        )));
});

it('fails an explicit HTTP/3 gate when the HTTP/3 subjects did not run', function (): void {
    [$status, $stdout, $stderr] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\HttpClient\\Http3Bench', 'benchGet1mH3', ...['psr-components' => '1', 'guzzle' => '1', 'symfony' => '2']),
        benchSubject('\\PsrComponents\\Benchmarks\\Log\\LoggerBench', 'benchLine', ...['psr-components' => '1', 'monolog' => '1']),
    ), '--http3=gated');

    expect($status)->toBe(1)
        ->and($stderr)->toBe('')
        ->and($stdout)->not->toContain('within 1.10x')
        ->and($stdout)->toEndWith(
            'HttpClient\\Http3Bench::benchSmallGetH3 is not in the report, so the HTTP/3 gate has nothing to check; check that caddy is on PATH and that libcurl has HTTP/3 where phpbench ran.' . PHP_EOL
            . 'HttpClient\\Http3Bench::benchConcurrent20H3 is not in the report, so the HTTP/3 gate has nothing to check; check that caddy is on PATH and that libcurl has HTTP/3 where phpbench ran.' . PHP_EOL,
        );
});

it('fails an explicit HTTP/3 gate on a report with no gated namespace at all', function (): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\X\\MessageBench', 'benchA', ...['psr-components' => '1', 'nyholm' => '1']),
    ), '--http3=gated');

    expect($status)->toBe(1)
        ->and($stdout)->not->toContain('nothing is gated')
        ->and($stdout)->toEndWith('HttpClient\\Http3Bench::benchConcurrent20H3 is not in the report, so the HTTP/3 gate has nothing to check; check that caddy is on PATH and that libcurl has HTTP/3 where phpbench ran.' . PHP_EOL);
});

it('stays lenient about missing HTTP/3 subjects unless the gate is asked for', function (array $options): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\Log\\LoggerBench', 'benchLine', ...['psr-components' => '1', 'monolog' => '1']),
    ), ...$options);

    expect($status)->toBe(0)
        ->and($stdout)->toEndWith('psr-components is within 1.10x of its fastest competitor on every gated benchmark.' . PHP_EOL);
})->with([
    'by default' => [[]],
    'reported' => [['--http3=reported']],
]);

it('gates HTTP/3 by default exactly when the psr_http extension is loaded', function (): void {
    [$status, $stdout] = runBench(benchXml(
        benchSubject('\\PsrComponents\\Benchmarks\\HttpClient\\Http3Bench', 'benchGet1mH3', ...['psr-components' => '1.20', 'guzzle' => '1', 'symfony' => '2']),
    ));

    $loaded = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('echo extension_loaded("psr_http") ? "yes" : "no";'))) === 'yes';

    expect($status)->toBe($loaded ? 1 : 0)
        ->and(str_contains($stdout, 'is reported, not gated: HTTP/3 is gated with the psr_http extension loaded'))->toBe(!$loaded);
});
