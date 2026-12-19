<?php

declare(strict_types=1);

it('exits 2 when a subject has neither the gated nor the reported baseline', function (): void {
    $report = tempnam(sys_get_temp_dir(), 'bench');
    file_put_contents($report, '<phpbench><suite>'
        . '<benchmark class="\\X\\MessageBench"><subject name="benchA"><variant><parameter-set name="psr-components"/><iteration time-avg="1"/></variant><variant><parameter-set name="nyholm"/><iteration time-avg="1"/></variant></subject></benchmark>'
        . '<benchmark class="\\X\\TypoBench"><subject name="benchB"><variant><parameter-set name="psr-components"/><iteration time-avg="1"/></variant><variant><parameter-set name="nyhom"/><iteration time-avg="1"/></variant></subject></benchmark>'
        . '</suite></phpbench>');
    $process = proc_open([PHP_BINARY, __DIR__ . '/../../bin/bench', 'compare', $report], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    $status = proc_close($process);
    unlink($report);

    expect($status)->toBe(2)
        ->and($stderr)->toBe('TypoBench::benchB has no "nyholm", "monolog", "symfony", "guzzle", or "relay" results.' . PHP_EOL)
        ->and($stdout)->not->toContain('within');
});
