<?php

declare(strict_types=1);

use PsrComponents\Tools\Bench\Comparison;

function benchReport(): Comparison
{
    return Comparison::fromXml((string) file_get_contents(__DIR__ . '/../Fixtures/bench.xml'));
}

it('takes the fastest iteration of each implementation and divides by the baseline', function (): void {
    expect(benchReport()->ratios('nyholm', 'psr-components'))->toEqualWithDelta(['PsrComponents\\Benchmarks\\HttpMessage\\MessageBench::benchA' => 0.7 / 0.9, 'PsrComponents\\Benchmarks\\HttpMessage\\MessageBench::benchB' => 1.2], 0.0001)
        ->and(benchReport()->ratios('nyholm', 'guzzle'))->toEqualWithDelta(['PsrComponents\\Benchmarks\\HttpMessage\\MessageBench::benchA' => 4.0 / 0.9, 'PsrComponents\\Benchmarks\\HttpMessage\\MessageBench::benchB' => 1.45], 0.0001);
});

it('fails each subject over the limit', function (): void {
    expect(benchReport()->failures('nyholm', 'psr-components', 1.10))->toBe(["HttpMessage\\MessageBench::benchB: psr-components takes 1.20x nyholm's time (limit 1.10x)."])
        ->and(benchReport()->failures('nyholm', 'psr-components', 1.30))->toBe([]);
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

it('refuses a subject without the candidate, or a report where no subject has the baseline', function (): void {
    $xml = '<phpbench><suite><benchmark class="\X\OnlyBench"><subject name="benchC"><variant><parameter-set name="psr-components"/><iteration time-avg="1"/></variant></subject></benchmark></suite></phpbench>';

    expect(fn() => Comparison::fromXml($xml)->ratios('nyholm', 'psr-components'))->toThrow(RuntimeException::class, 'No subject has "nyholm" results.')
        ->and(fn() => Comparison::fromXml($xml)->ratios('psr-components', 'guzzle'))->toThrow(RuntimeException::class, 'OnlyBench::benchC has no "guzzle" results.')
        ->and(fn() => Comparison::fromXml($xml)->table('nyholm'))->toThrow(RuntimeException::class, 'OnlyBench::benchC has no "nyholm" results.')
        ->and(fn() => Comparison::fromXml($xml)->table('nyholm', 'monolog'))->toThrow(RuntimeException::class, 'OnlyBench::benchC has no "nyholm" or "monolog" results.')
        ->and(fn() => Comparison::fromXml($xml)->table('nyholm', 'monolog', 'symfony'))->toThrow(RuntimeException::class, 'OnlyBench::benchC has no "nyholm", "monolog", or "symfony" results.');
});

function mixedReport(): Comparison
{
    $variant = static fn(string $set, string $time): string => "<variant><parameter-set name=\"{$set}\"/><iteration time-avg=\"{$time}\"/></variant>";

    return Comparison::fromXml('<phpbench><suite>'
        . '<benchmark class="\X\MessageBench"><subject name="benchA">' . $variant('psr-components', '1') . $variant('nyholm', '2') . '</subject></benchmark>'
        . '<benchmark class="\X\LoggerBench"><subject name="benchLine">' . $variant('psr-components', '3') . $variant('monolog', '1.5') . '</subject></benchmark>'
        . '</suite></phpbench>');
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

it('gates only subjects that have the gated baseline', function (): void {
    expect(mixedReport()->ratios('nyholm', 'psr-components'))->toBe(['X\\MessageBench::benchA' => 0.5])
        ->and(mixedReport()->failures('nyholm', 'psr-components', 1.10))->toBe([]);
});

function packagedReport(): Comparison
{
    $subject = static fn(string $package, string $class, string $name, string $ours, string $theirs): string => "<benchmark class=\"\\PsrComponents\\Benchmarks\\{$package}\\{$class}\"><subject name=\"{$name}\">"
        . "<variant><parameter-set name=\"psr-components\"/><iteration time-avg=\"{$ours}\"/></variant>"
        . "<variant><parameter-set name=\"symfony\"/><iteration time-avg=\"{$theirs}\"/></variant></subject></benchmark>";

    return Comparison::fromXml('<phpbench><suite>'
        . $subject('Cache', 'CacheBench', 'benchHit', '1.2', '1')
        . $subject('Cache', 'ApcuBench', 'benchApcuHitTtl', '2', '1')
        . $subject('Container', 'ContainerBench', 'benchGet', '3', '1')
        . $subject('SimpleCache', 'SimpleCacheBench', 'benchGet', '0.9', '1')
        . '</suite></phpbench>');
}

it('gates a baseline only in the benchmark namespaces it names', function (): void {
    expect(packagedReport()->failures('symfony', 'psr-components', 1.10, ['Cache', 'SimpleCache']))->toBe([
        "Cache\\CacheBench::benchHit: psr-components takes 1.20x symfony's time (limit 1.10x).",
        "Cache\\ApcuBench::benchApcuHitTtl: psr-components takes 2.00x symfony's time (limit 1.10x).",
    ])
        ->and(packagedReport()->failures('symfony', 'psr-components', 1.10))->toHaveCount(3);
});

it('reports the subjects it is told not to gate', function (): void {
    expect(packagedReport()->failures('symfony', 'psr-components', 1.10, ['Cache', 'SimpleCache'], ['PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchApcuHitTtl']))->toBe(["Cache\\CacheBench::benchHit: psr-components takes 1.20x symfony's time (limit 1.10x)."])
        ->and(packagedReport()->failures('symfony', 'psr-components', 1.30, ['Cache'], ['PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchApcuHitTtl']))->toBe([]);
});

it('fails a gated subject that lacks the baseline or the candidate, unless it is reported only', function (): void {
    $report = Comparison::fromXml('<phpbench><suite>'
        . namedSubject('\\PsrComponents\\Benchmarks\\Cache\\CacheBench', 'benchOurs', ...['psr-components' => '1'])
        . namedSubject('\\PsrComponents\\Benchmarks\\Cache\\CacheBench', 'benchBoth', ...['psr-components' => '1.2', 'symfony' => '1'])
        . namedSubject('\\PsrComponents\\Benchmarks\\SimpleCache\\SimpleCacheBench', 'benchTheirs', ...['symfony' => '1'])
        . namedSubject('\\PsrComponents\\Benchmarks\\Cache\\ApcuBench', 'benchReported', ...['psr-components' => '1'])
        . namedSubject('\\PsrComponents\\Benchmarks\\Log\\LoggerBench', 'benchLine', ...['psr-components' => '1', 'monolog' => '1'])
        . '</suite></phpbench>');

    expect($report->failures('symfony', 'psr-components', 1.10, ['Cache', 'SimpleCache'], ['PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchReported']))->toBe([
        'Cache\\CacheBench::benchOurs has no "symfony" results; a gated subject needs "psr-components" and "symfony" results.',
        'SimpleCache\\SimpleCacheBench::benchTheirs has no "psr-components" results; a gated subject needs "psr-components" and "symfony" results.',
        "Cache\\CacheBench::benchBoth: psr-components takes 1.20x symfony's time (limit 1.10x).",
    ])
        ->and(packagedReport()->failures('nyholm', 'psr-components', 1.10, ['SimpleCache']))->toBe(['SimpleCache\\SimpleCacheBench::benchGet has no "nyholm" results; a gated subject needs "psr-components" and "nyholm" results.']);
});

it('passes a gate whose namespaces have no subjects in the report, and says whether a report covers them', function (): void {
    expect(mixedReport()->failures('symfony', 'psr-components', 1.10, ['Cache', 'SimpleCache']))->toBe([])
        ->and(mixedReport()->covers(['Cache', 'SimpleCache']))->toBeFalse()
        ->and(packagedReport()->covers(['Log', 'SimpleCache']))->toBeTrue();
});

it('names a subject by its path under Benchmarks, or nothing when the report lacks it', function (): void {
    expect(packagedReport()->name('PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchApcuHitTtl'))->toBe('Cache\\ApcuBench::benchApcuHitTtl')
        ->and(packagedReport()->name('PsrComponents\\Benchmarks\\Cache\\ApcuBench::benchApcuMiss'))->toBeNull();
});

function namedSubject(string $class, string $name, string ...$times): string
{
    $variants = '';

    foreach ($times as $set => $time) {
        $variants .= "<variant><parameter-set name=\"{$set}\"/><iteration time-avg=\"{$time}\"/></variant>";
    }

    return "<benchmark class=\"{$class}\"><subject name=\"{$name}\">{$variants}</subject></benchmark>";
}

it('keys subjects by class and prints them by their path under Benchmarks', function (): void {
    $report = Comparison::fromXml('<phpbench><suite>'
        . namedSubject('\\PsrComponents\\Benchmarks\\Cache\\SameBench', 'benchA', ...['psr-components' => '3', 'symfony' => '1'])
        . namedSubject('\\PsrComponents\\Benchmarks\\Log\\SameBench', 'benchA', ...['psr-components' => '1', 'monolog' => '1'])
        . '</suite></phpbench>');

    expect($report->table('symfony', 'monolog'))->toBe(implode(PHP_EOL, [
        'Cache\\SameBench::benchA',
        '  psr-components     3.000μs  3.00x',
        '  symfony            1.000μs  1.00x',
        'Log\\SameBench::benchA',
        '  psr-components     1.000μs  1.00x',
        '  monolog            1.000μs  1.00x',
    ]) . PHP_EOL)
        ->and($report->ratios('monolog', 'psr-components'))->toBe(['PsrComponents\\Benchmarks\\Log\\SameBench::benchA' => 1.0])
        ->and($report->failures('symfony', 'psr-components', 1.10, ['Cache']))->toBe(["Cache\\SameBench::benchA: psr-components takes 3.00x symfony's time (limit 1.10x)."])
        ->and($report->failures('symfony', 'psr-components', 1.10, ['Cache'], ['PsrComponents\\Benchmarks\\Cache\\SameBench::benchA']))->toBe([]);
});

it('gates a nested benchmark namespace on its first segment', function (): void {
    $report = Comparison::fromXml('<phpbench><suite>'
        . namedSubject('\\PsrComponents\\Benchmarks\\Cache\\Apcu\\DeepBench', 'benchB', ...['psr-components' => '3', 'symfony' => '1'])
        . namedSubject('\\PsrComponents\\Benchmarks\\Container\\Cache\\OtherBench', 'benchC', ...['psr-components' => '3', 'symfony' => '1'])
        . '</suite></phpbench>');

    expect($report->failures('symfony', 'psr-components', 1.10, ['Cache']))->toBe(["Cache\\Apcu\\DeepBench::benchB: psr-components takes 3.00x symfony's time (limit 1.10x)."]);
});

it('refuses a report that is not XML or has no iterations', function (string $xml, string $message): void {
    expect(fn() => Comparison::fromXml($xml))->toThrow(RuntimeException::class, $message);
})->with([
    'not xml' => ['not xml', 'The benchmark report is not valid XML.'],
    'empty' => ['', 'The benchmark report is not valid XML.'],
    'no results' => ['<phpbench/>', 'The benchmark report has no results; check that phpbench found the benchmarks.'],
    'missing time' => ['<phpbench><suite><benchmark class="X"><subject name="s"><variant><parameter-set name="a"/><iteration time-net="1"/></variant></subject></benchmark></suite></phpbench>', 'X::s (a) has a time that is not positive.'],
    'no iterations' => ['<phpbench><suite><benchmark class="X"><subject name="s"><variant><parameter-set name="a"/></variant></subject></benchmark></suite></phpbench>', 'X::s (a) has no iterations.'],
]);
