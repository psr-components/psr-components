<?php

declare(strict_types=1);

use PsrComponents\Tools\Bench\Comparison;

function benchReport(): Comparison
{
    return Comparison::fromXml((string) file_get_contents(__DIR__ . '/../Fixtures/bench.xml'));
}

function namedSubject(string $class, string $name, string ...$times): string
{
    $variants = '';

    foreach ($times as $set => $time) {
        $variants .= "<variant><parameter-set name=\"{$set}\"/><iteration time-avg=\"{$time}\"/></variant>";
    }

    return "<benchmark class=\"{$class}\"><subject name=\"{$name}\">{$variants}</subject></benchmark>";
}

function subjects(string ...$subjects): Comparison
{
    return Comparison::fromXml('<phpbench><suite>' . implode('', $subjects) . '</suite></phpbench>');
}

it('takes the fastest iteration of each implementation and gates it against the fastest competitor', function (): void {
    expect(benchReport()->failures(['HttpMessage' => ['nyholm', 'guzzle']], 'psr-components', 1.10))->toBe(["HttpMessage\\MessageBench::benchB: psr-components takes 1.20x nyholm's time (limit 1.10x)."])
        ->and(benchReport()->failures(['HttpMessage' => ['nyholm', 'guzzle']], 'psr-components', 1.30))->toBe([])
        ->and(benchReport()->failures(['HttpMessage' => ['guzzle']], 'psr-components', 1.10))->toBe([]);
});

it('names the competitor a subject is gated against, the fastest of those listed, and the first listed on a tie', function (): void {
    $report = subjects(
        namedSubject('\\PsrComponents\\Benchmarks\\HttpClient\\ClientBench', 'benchGuzzleFaster', ...['psr-components' => '1.2', 'symfony' => '2', 'guzzle' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\HttpClient\\ClientBench', 'benchSymfonyFaster', ...['psr-components' => '1.5', 'guzzle' => '2', 'symfony' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\HttpClient\\ClientBench', 'benchTie', ...['psr-components' => '3', 'guzzle' => '1', 'symfony' => '1']),
    );

    expect($report->failures(['HttpClient' => ['symfony', 'guzzle']], 'psr-components', 1.10))->toBe([
        "HttpClient\\ClientBench::benchGuzzleFaster: psr-components takes 1.20x guzzle's time (limit 1.10x).",
        "HttpClient\\ClientBench::benchSymfonyFaster: psr-components takes 1.50x symfony's time (limit 1.10x).",
        "HttpClient\\ClientBench::benchTie: psr-components takes 3.00x symfony's time (limit 1.10x).",
    ]);
});

it('gates against the competitors a subject has when it lacks some of those listed', function (): void {
    $report = subjects(namedSubject('\\PsrComponents\\Benchmarks\\Container\\ContainerBench', 'benchGetShared', ...['psr-components' => '1.05', 'league' => '1']));

    expect($report->failures(['Container' => ['symfony', 'php-di', 'league']], 'psr-components', 1.10))->toBe([])
        ->and($report->failures(['Container' => ['symfony', 'php-di', 'league']], 'psr-components', 1.04))->toBe(["Container\\ContainerBench::benchGetShared: psr-components takes 1.05x league's time (limit 1.04x)."]);
});

it('gates only the candidate, so other variants of ours are reported', function (): void {
    $report = subjects(namedSubject('\\PsrComponents\\Benchmarks\\HttpHandlers\\PipelineBench', 'benchHandle', ...['psr-components' => '1', 'psr-components-lazy' => '5', 'relay' => '1', 'stratigility' => '2']));

    expect($report->failures(['HttpHandlers' => ['relay', 'stratigility']], 'psr-components', 1.10))->toBe([]);
});

it('prints every subject and implementation with its ratio to the baseline', function (): void {
    expect(benchReport()->table('nyholm'))->toBe(implode(PHP_EOL, [
        'HttpMessage\\MessageBench::benchA',
        '  psr-components     0.700μs  0.78x',
        '  nyholm             0.900μs  1.00x',
        '  guzzle             4.000μs  4.44x',
        'HttpMessage\\MessageBench::benchB',
        '  psr-components     2.400μs  1.20x',
        '  nyholm             2.000μs  1.00x',
        '  guzzle             2.900μs  1.45x',
    ]) . PHP_EOL);
});

it('refuses to print a subject that has none of the baselines', function (): void {
    $xml = '<phpbench><suite><benchmark class="\X\OnlyBench"><subject name="benchC"><variant><parameter-set name="psr-components"/><iteration time-avg="1"/></variant></subject></benchmark></suite></phpbench>';

    expect(fn() => Comparison::fromXml($xml)->table('nyholm'))->toThrow(RuntimeException::class, 'OnlyBench::benchC has no "nyholm" results.')
        ->and(fn() => Comparison::fromXml($xml)->table('nyholm', 'monolog'))->toThrow(RuntimeException::class, 'OnlyBench::benchC has no "nyholm" or "monolog" results.')
        ->and(fn() => Comparison::fromXml($xml)->table('nyholm', 'monolog', 'symfony'))->toThrow(RuntimeException::class, 'OnlyBench::benchC has no "nyholm", "monolog", or "symfony" results.');
});

function mixedReport(): Comparison
{
    return subjects(
        namedSubject('\\X\\MessageBench', 'benchA', ...['psr-components' => '1', 'nyholm' => '2']),
        namedSubject('\\X\\LoggerBench', 'benchLine', ...['psr-components' => '3', 'monolog' => '1.5']),
    );
}

it('reports a subject against the first baseline it has', function (): void {
    expect(mixedReport()->table('nyholm', 'monolog'))->toBe(implode(PHP_EOL, [
        'MessageBench::benchA',
        '  psr-components     1.000μs  0.50x',
        '  nyholm             2.000μs  1.00x',
        'LoggerBench::benchLine',
        '  psr-components     3.000μs  2.00x',
        '  monolog            1.500μs  1.00x',
    ]) . PHP_EOL);
});

it('gates no subject outside the benchmark namespaces it names', function (): void {
    expect(mixedReport()->failures(['HttpMessage' => ['nyholm'], 'Log' => ['monolog']], 'psr-components', 1.10))->toBe([]);
});

function packagedReport(): Comparison
{
    $subject = static fn(string $package, string $class, string $name, string $ours, string $theirs): string => namedSubject("\\PsrComponents\\Benchmarks\\{$package}\\{$class}", $name, ...['psr-components' => $ours, 'symfony' => $theirs]);

    return subjects(
        $subject('Cache', 'CacheBench', 'benchHit', '1.2', '1'),
        $subject('Cache', 'ApcuBench', 'benchApcuHitTtl', '2', '1'),
        $subject('Container', 'ContainerBench', 'benchGet', '3', '1'),
        $subject('SimpleCache', 'SimpleCacheBench', 'benchGet', '0.9', '1'),
    );
}

it('gates each benchmark namespace against its own competitors', function (): void {
    expect(packagedReport()->failures(['Cache' => ['symfony'], 'SimpleCache' => ['symfony']], 'psr-components', 1.10))->toBe([
        "Cache\\CacheBench::benchHit: psr-components takes 1.20x symfony's time (limit 1.10x).",
        "Cache\\ApcuBench::benchApcuHitTtl: psr-components takes 2.00x symfony's time (limit 1.10x).",
    ])
        ->and(packagedReport()->failures(['Cache' => ['symfony'], 'Container' => ['symfony'], 'SimpleCache' => ['symfony']], 'psr-components', 1.10))->toHaveCount(3);
});

it('reports the subjects it is told not to gate', function (): void {
    expect(packagedReport()->failures(['Cache' => ['symfony'], 'SimpleCache' => ['symfony']], 'psr-components', 1.10, ['PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchApcuHitTtl']))->toBe(["Cache\\CacheBench::benchHit: psr-components takes 1.20x symfony's time (limit 1.10x)."])
        ->and(packagedReport()->failures(['Cache' => ['symfony']], 'psr-components', 1.30, ['PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchApcuHitTtl']))->toBe([]);
});

it('fails a gated subject that lacks the candidate or every competitor, unless it is reported only', function (): void {
    $report = subjects(
        namedSubject('\\PsrComponents\\Benchmarks\\Cache\\CacheBench', 'benchOurs', ...['psr-components' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\Cache\\CacheBench', 'benchBoth', ...['psr-components' => '1.2', 'symfony' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\SimpleCache\\SimpleCacheBench', 'benchTheirs', ...['symfony' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\Cache\\ApcuBench', 'benchReported', ...['psr-components' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\HttpHandlers\\PipelineBench', 'benchOurs', ...['psr-components' => '1', 'psr-components-lazy' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\HttpHandlers\\PipelineBench', 'benchNobody', ...['psr-components-lazy' => '1', 'monolog' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\HttpHandlers\\PipelineBench', 'benchTheirs', ...['stratigility' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\Log\\LoggerBench', 'benchLine', ...['psr-components' => '1', 'monolog' => '1']),
    );

    expect($report->failures(['Cache' => ['symfony'], 'SimpleCache' => ['symfony'], 'HttpHandlers' => ['relay', 'stratigility']], 'psr-components', 1.10, ['PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchReported']))->toBe([
        'Cache\\CacheBench::benchOurs has no "symfony" results; a gated subject needs "psr-components" and "symfony" results.',
        'SimpleCache\\SimpleCacheBench::benchTheirs has no "psr-components" results; a gated subject needs "psr-components" and "symfony" results.',
        'HttpHandlers\\PipelineBench::benchOurs has no "relay" or "stratigility" results; a gated subject needs "psr-components" and "relay" or "stratigility" results.',
        'HttpHandlers\\PipelineBench::benchNobody has no "psr-components", "relay", or "stratigility" results; a gated subject needs "psr-components" and "relay" or "stratigility" results.',
        'HttpHandlers\\PipelineBench::benchTheirs has no "psr-components" results; a gated subject needs "psr-components" and "relay" or "stratigility" results.',
        "Cache\\CacheBench::benchBoth: psr-components takes 1.20x symfony's time (limit 1.10x).",
    ])
        ->and(packagedReport()->failures(['SimpleCache' => ['nyholm']], 'psr-components', 1.10))->toBe(['SimpleCache\\SimpleCacheBench::benchGet has no "nyholm" results; a gated subject needs "psr-components" and "nyholm" results.']);
});

it('passes a gate whose namespaces have no subjects in the report, and says whether a report covers them', function (): void {
    expect(mixedReport()->failures(['Cache' => ['symfony'], 'SimpleCache' => ['symfony']], 'psr-components', 1.10))->toBe([])
        ->and(mixedReport()->covers(['Cache', 'SimpleCache']))->toBeFalse()
        ->and(packagedReport()->covers(['Log', 'SimpleCache']))->toBeTrue();
});

it('names a subject by its path under Benchmarks, or nothing when the report lacks it', function (): void {
    expect(packagedReport()->name('PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchApcuHitTtl'))->toBe('Cache\\ApcuBench::benchApcuHitTtl')
        ->and(packagedReport()->name('PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchApcuMiss'))->toBeNull();
});

it('says whether a subject has results from an implementation', function (): void {
    $report = subjects(namedSubject('\\PsrComponents\\Benchmarks\\HttpClient\\Http3Bench', 'benchGet1mH3', ...['psr-components-php' => '2', 'guzzle' => '1']));

    expect($report->has('PsrComponents\\Benchmarks\\HttpClient\\Http3Bench::benchGet1mH3', 'psr-components-php'))->toBeTrue()
        ->and($report->has('PsrComponents\\Benchmarks\\HttpClient\\Http3Bench::benchGet1mH3', 'psr-components'))->toBeFalse()
        ->and($report->has('PsrComponents\\Benchmarks\\HttpClient\\Http3Bench::benchSmallGetH3', 'guzzle'))->toBeFalse();
});

it('keys subjects by class and prints them by their path under Benchmarks', function (): void {
    $report = subjects(
        namedSubject('\\PsrComponents\\Benchmarks\\Cache\\SameBench', 'benchA', ...['psr-components' => '3', 'symfony' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\Log\\SameBench', 'benchA', ...['psr-components' => '1', 'monolog' => '1']),
    );

    expect($report->table('symfony', 'monolog'))->toBe(implode(PHP_EOL, [
        'Cache\\SameBench::benchA',
        '  psr-components     3.000μs  3.00x',
        '  symfony            1.000μs  1.00x',
        'Log\\SameBench::benchA',
        '  psr-components     1.000μs  1.00x',
        '  monolog            1.000μs  1.00x',
    ]) . PHP_EOL)
        ->and($report->failures(['Cache' => ['symfony'], 'Log' => ['monolog']], 'psr-components', 1.10))->toBe(["Cache\\SameBench::benchA: psr-components takes 3.00x symfony's time (limit 1.10x)."])
        ->and($report->failures(['Cache' => ['symfony'], 'Log' => ['monolog']], 'psr-components', 1.10, ['PsrComponents\\Benchmarks\\Cache\\SameBench::benchA']))->toBe([]);
});

it('gates a nested benchmark namespace on its first segment', function (): void {
    $report = subjects(
        namedSubject('\\PsrComponents\\Benchmarks\\Cache\\Apcu\\DeepBench', 'benchB', ...['psr-components' => '3', 'symfony' => '1']),
        namedSubject('\\PsrComponents\\Benchmarks\\Container\\Cache\\OtherBench', 'benchC', ...['psr-components' => '3', 'symfony' => '1']),
    );

    expect($report->failures(['Cache' => ['symfony']], 'psr-components', 1.10))->toBe(["Cache\\Apcu\\DeepBench::benchB: psr-components takes 3.00x symfony's time (limit 1.10x)."]);
});

function unnamedVariant(): string
{
    return '<variant><parameter-set name=""/><iteration time-avg="1"/></variant>';
}

it('leaves out a subject that did not run here, whose only variant has an empty parameter set', function (): void {
    $absent = '<benchmark class="\\PsrComponents\\Benchmarks\\Async\\TcpBench"><subject name="benchConnect1000">' . unnamedVariant() . '</subject></benchmark>';
    $report = subjects($absent, namedSubject('\\PsrComponents\\Benchmarks\\Log\\LoggerBench', 'benchLine', ...['psr-components' => '1', 'monolog' => '1']));
    $subject = 'PsrComponents\\Benchmarks\\Async\\TcpBench::benchConnect1000';

    expect($report->name($subject))->toBeNull()
        ->and($report->has($subject, ''))->toBeFalse()
        ->and($report->covers(['Async']))->toBeFalse()
        ->and($report->failures(['Async' => ['amphp', 'react'], 'Log' => ['monolog']], 'psr-components', 1.10))->toBe([])
        ->and($report->table('monolog'))->toBe(implode(PHP_EOL, [
            'Log\\LoggerBench::benchLine',
            '  psr-components     1.000μs  1.00x',
            '  monolog            1.000μs  1.00x',
        ]) . PHP_EOL);
});

it('still judges a gated subject that has named variants beside an empty parameter set', function (): void {
    $variants = unnamedVariant() . '<variant><parameter-set name="psr-components"/><iteration time-avg="3"/></variant><variant><parameter-set name="react"/><iteration time-avg="1"/></variant>';
    $report = subjects('<benchmark class="\\PsrComponents\\Benchmarks\\Async\\TcpBench"><subject name="benchEcho1000">' . $variants . '</subject></benchmark>');
    $subject = 'PsrComponents\\Benchmarks\\Async\\TcpBench::benchEcho1000';

    expect($report->failures(['Async' => ['amphp', 'react']], 'psr-components', 1.10))->toBe(["Async\\TcpBench::benchEcho1000: psr-components takes 3.00x react's time (limit 1.10x)."])
        ->and($report->covers(['Async']))->toBeTrue()
        ->and($report->has($subject, 'react'))->toBeTrue()
        ->and($report->has($subject, ''))->toBeFalse()
        ->and($report->table('react'))->toBe(implode(PHP_EOL, [
            'Async\\TcpBench::benchEcho1000',
            '  psr-components     3.000μs  3.00x',
            '  react              1.000μs  1.00x',
        ]) . PHP_EOL);
});

it('says whether any subject of a benchmark class is in the report, not counting one that did not run here', function (): void {
    $absent = '<benchmark class="\\PsrComponents\\Benchmarks\\Async\\UdpBench"><subject name="benchEcho"> ' . unnamedVariant() . '</subject></benchmark>';
    $report = subjects($absent, namedSubject('\\PsrComponents\\Benchmarks\\Async\\TcpBench', 'benchEcho1000', ...['psr-components' => '1', 'react' => '1']));

    expect($report->ran('PsrComponents\\Benchmarks\\Async\\TcpBench'))->toBeTrue()
        ->and($report->ran('PsrComponents\\Benchmarks\\Async\\Tcp'))->toBeFalse()
        ->and($report->ran('PsrComponents\\Benchmarks\\Async\\UdpBench'))->toBeFalse()
        ->and($report->ran('PsrComponents\\Benchmarks\\Async\\TlsBench'))->toBeFalse();
});

it('refuses a report that is not XML or has no iterations', function (string $xml, string $message): void {
    expect(fn() => Comparison::fromXml($xml))->toThrow(RuntimeException::class, $message);
})->with([
    'not xml' => ['not xml', 'The benchmark report is not valid XML.'],
    'empty' => ['', 'The benchmark report is not valid XML.'],
    'no results' => ['<phpbench/>', 'The benchmark report has no results; check that phpbench found the benchmarks.'],
    'only variants with an empty parameter set' => ['<phpbench><suite><benchmark class="X"><subject name="s">' . unnamedVariant() . '</subject><subject name="t">' . unnamedVariant() . '</subject></benchmark></suite></phpbench>', 'The benchmark report has no results; check that phpbench found the benchmarks.'],
    'missing time' => ['<phpbench><suite><benchmark class="X"><subject name="s"><variant><parameter-set name="a"/><iteration time-net="1"/></variant></subject></benchmark></suite></phpbench>', 'X::s (a) has a time that is not positive.'],
    'no iterations' => ['<phpbench><suite><benchmark class="X"><subject name="s"><variant><parameter-set name="a"/></variant></subject></benchmark></suite></phpbench>', 'X::s (a) has no iterations.'],
]);
