<?php

declare(strict_types=1);

/**
 * @return array{int, string, string}
 */
function runBench(string $xml): array
{
    $report = tempnam(sys_get_temp_dir(), 'bench');
    file_put_contents($report, $xml);
    $process = proc_open([PHP_BINARY, __DIR__ . '/../../bin/bench', 'compare', $report], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    $status = proc_close($process);
    unlink($report);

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

it('exits 2 when a subject has neither the gated nor the reported baseline', function (): void {
    [$status, $stdout, $stderr] = runBench('<phpbench><suite>'
        . benchSubject('\\X\\MessageBench', 'benchA', ...['psr-components' => '1', 'nyholm' => '1'])
        . benchSubject('\\X\\TypoBench', 'benchB', ...['psr-components' => '1', 'nyhom' => '1'])
        . '</suite></phpbench>');

    expect($status)->toBe(2)
        ->and($stderr)->toBe('TypoBench::benchB has no "nyholm", "monolog", "symfony", "guzzle", or "relay" results.' . PHP_EOL)
        ->and($stdout)->not->toContain('within');
});

it('fails a cache benchmark that has no symfony result', function (): void {
    [$status, $stdout, $stderr] = runBench('<phpbench><suite>'
        . benchSubject('\\PsrComponents\\Benchmarks\\HttpMessage\\MessageBench', 'benchA', ...['psr-components' => '1', 'nyholm' => '1'])
        . benchSubject('\\PsrComponents\\Benchmarks\\Cache\\CacheBench', 'benchMemoryHit', ...['psr-components' => '1', 'monolog' => '1'])
        . '</suite></phpbench>');

    expect($status)->toBe(1)
        ->and($stderr)->toBe('')
        ->and($stdout)->not->toContain('reported, not gated')
        ->and($stdout)->toEndWith('Cache\\CacheBench::benchMemoryHit has no "symfony" results; a gated subject needs "psr-components" and "symfony" results.' . PHP_EOL);
});

it('skips the symfony/cache gate and says so when the report has no cache benchmarks', function (): void {
    [$status, $stdout, $stderr] = runBench('<phpbench><suite>'
        . benchSubject('\\PsrComponents\\Benchmarks\\HttpMessage\\MessageBench', 'benchA', ...['psr-components' => '1', 'nyholm' => '1'])
        . '</suite></phpbench>');

    expect($status)->toBe(0)
        ->and($stderr)->toBe('')
        ->and($stdout)->toContain('The report has no Cache or SimpleCache benchmarks, so nothing is gated against symfony/cache.' . PHP_EOL)
        ->and($stdout)->not->toContain('reported, not gated')
        ->and($stdout)->toEndWith('psr-components is within 1.10x of nyholm on every gated benchmark.' . PHP_EOL);
});

it('gates factory benchmarks against nyholm, except opening a file, and reports clock benchmarks against symfony', function (string $request, int $expected): void {
    [$status, $stdout, $stderr] = runBench('<phpbench><suite>'
        . benchSubject('\\PsrComponents\\Benchmarks\\HttpFactory\\FactoryBench', 'benchCreateRequest', ...['psr-components' => $request, 'nyholm' => '1', 'guzzle' => '3'])
        . benchSubject('\\PsrComponents\\Benchmarks\\HttpFactory\\FactoryBench', 'benchCreateStreamFromFile', ...['psr-components' => '1.3', 'nyholm' => '1', 'guzzle' => '2'])
        . benchSubject('\\PsrComponents\\Benchmarks\\Clock\\ClockBench', 'benchFakeSleep', ...['psr-components' => '2', 'symfony' => '1'])
        . '</suite></phpbench>');

    expect($status)->toBe($expected)
        ->and($stderr)->toBe('')
        ->and($stdout)->toContain('HttpFactory\\FactoryBench::benchCreateStreamFromFile is reported, not gated: HttpFactory rejects a directory with one stat() before fopen(), where nyholm/psr7 opens it and fails on the first read.' . PHP_EOL)
        ->and($stdout)->not->toContain('benchCreateStreamFromFile: psr-components takes')
        ->and($stdout)->toContain('Clock\\ClockBench::benchFakeSleep' . PHP_EOL . '  psr-components     2.000μs  2.00x' . PHP_EOL)
        ->and($stdout)->not->toContain('benchFakeSleep: psr-components takes');

    if ($expected === 1) {
        expect($stdout)->toContain("HttpFactory\\FactoryBench::benchCreateRequest: psr-components takes 1.20x nyholm's time (limit 1.10x).");
    } else {
        expect($stdout)->toEndWith('psr-components is within 1.10x of nyholm on every gated benchmark.' . PHP_EOL);
    }
})->with([
    'over the limit' => ['1.2', 1],
    'within the limit' => ['1.05', 0],
]);

it('gates cache benchmarks against symfony/cache, except the APCu TTL hit, and reports other symfony comparisons', function (string $cache, int $expected): void {
    [$status, $stdout, $stderr] = runBench('<phpbench><suite>'
        . benchSubject('\\PsrComponents\\Benchmarks\\HttpMessage\\MessageBench', 'benchA', ...['psr-components' => '1', 'nyholm' => '1.05'])
        . benchSubject('\\PsrComponents\\Benchmarks\\Cache\\CacheBench', 'benchMemoryHit', ...['psr-components' => $cache, 'symfony' => '1'])
        . benchSubject('\\PsrComponents\\Benchmarks\\Cache\\ApcuBench', 'benchApcuHitTtl', ...['psr-components' => '1.6', 'symfony' => '1'])
        . benchSubject('\\PsrComponents\\Benchmarks\\SimpleCache\\SimpleCacheBench', 'benchGetHit', ...['psr-components' => '0.7', 'symfony' => '1'])
        . benchSubject('\\PsrComponents\\Benchmarks\\Container\\ContainerBench', 'benchGet', ...['psr-components' => '3', 'symfony' => '1'])
        . '</suite></phpbench>');

    expect($status)->toBe($expected)
        ->and($stderr)->toBe('')
        ->and($stdout)->toContain(PHP_EOL . 'Cache\\ApcuBench::benchApcuHitTtl is reported, not gated: ')
        ->and($stdout)->not->toContain('ApcuBench::benchApcuHitTtl: psr-components takes')
        ->and($stdout)->toContain('Container\\ContainerBench::benchGet' . PHP_EOL)
        ->and($stdout)->not->toContain('ContainerBench::benchGet: psr-components takes');

    if ($expected === 1) {
        expect($stdout)->toContain("Cache\\CacheBench::benchMemoryHit: psr-components takes 1.20x symfony's time (limit 1.10x).")
            ->and($stdout)->not->toContain('within');
    } else {
        expect($stdout)->toEndWith('psr-components is within 1.10x of nyholm and of symfony/cache on every gated benchmark.' . PHP_EOL);
    }
})->with([
    'over the limit' => ['1.2', 1],
    'within the limit' => ['1.05', 0],
]);
