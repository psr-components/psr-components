<?php

declare(strict_types=1);

use PsrComponents\Tools\Bench\Comparison;

function benchReport(): Comparison
{
    return Comparison::fromXml((string) file_get_contents(__DIR__ . '/../Fixtures/bench.xml'));
}

it('takes the fastest iteration of each implementation and divides by the baseline', function (): void {
    expect(benchReport()->ratios('nyholm', 'psr-components'))->toEqualWithDelta(['MessageBench::benchA' => 0.7 / 0.9, 'MessageBench::benchB' => 1.2], 0.0001)
        ->and(benchReport()->ratios('nyholm', 'guzzle'))->toEqualWithDelta(['MessageBench::benchA' => 4.0 / 0.9, 'MessageBench::benchB' => 1.45], 0.0001);
});

it('fails each subject over the limit', function (): void {
    expect(benchReport()->failures('nyholm', 'psr-components', 1.10))->toBe(["MessageBench::benchB: psr-components takes 1.20x nyholm's time (limit 1.10x)."])
        ->and(benchReport()->failures('nyholm', 'psr-components', 1.30))->toBe([]);
});

it('prints every subject and implementation with its ratio to the baseline', function (): void {
    expect(benchReport()->table('nyholm'))->toBe(implode(PHP_EOL, [
        'MessageBench::benchA',
        '  psr-components     0.700μs  0.78x',
        '  nyholm             0.900μs  1.00x',
        '  guzzle             4.000μs  4.44x',
        'MessageBench::benchB',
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
    expect(mixedReport()->ratios('nyholm', 'psr-components'))->toBe(['MessageBench::benchA' => 0.5])
        ->and(mixedReport()->failures('nyholm', 'psr-components', 1.10))->toBe([]);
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
