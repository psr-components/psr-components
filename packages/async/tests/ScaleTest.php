<?php

declare(strict_types=1);

use PsrComponents\Async\Io;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Virtual;

it('runs 10,000 tasks at once', function (): void {
    $sum = 0;
    $limit = ini_get('memory_limit');

    if ($limit !== '-1') {
        ini_set('memory_limit', '1G');
    }

    try {
        [, $clock] = Virtual::scope(static function (Scope $scope) use (&$sum): void {
            for ($i = 0; $i < 10_000; ++$i) {
                $scope->spawn(static function () use (&$sum, $i): void {
                    Task::sleep($i % 10);
                    $sum += $i;
                });
            }
        });
    } finally {
        gc_collect_cycles();
        gc_mem_caches();
        ini_set('memory_limit', (string) $limit);
    }

    expect($sum)->toBe(49_995_000)->and(Virtual::elapsed($clock))->toBe(9.0);
});

it('spawns and finishes a million tasks in flat memory', function (): void {
    $batch = array_fill(0, 1_000, static fn(): int => 1);
    $measure = static function () use ($batch): int {
        for ($i = 0; $i < 100; ++$i) {
            Scope::all($batch);
        }

        gc_collect_cycles();

        return memory_get_usage();
    };
    $early = $measure();

    for ($i = 0; $i < 8; ++$i) {
        $measure();
    }

    $late = $measure();

    expect($late - $early)->toBeLessThan(1_048_576);
});

it('watches 2,000 streams', function (): void {
    $limits = posix_getrlimit();
    $soft = $limits['soft openfiles'];
    $hard = $limits['hard openfiles'];
    $raised = false;

    if ($soft !== 'unlimited' && $soft < 2_200) {
        if ($hard !== 'unlimited' && $hard < 2_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 2_200, $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : $hard)) {
            $this->markTestSkipped('The soft descriptor limit cannot be raised to 2,200.');
        }

        $raised = true;
    }

    try {
        $pairs = [];

        for ($i = 0; $i < 1_000; ++$i) {
            $pairs[] = Pairs::sockets();
        }

        $woken = 0;
        Scope::open(static function (Scope $scope) use ($pairs, &$woken): void {
            foreach ($pairs as [$reader]) {
                $scope->spawn(static function () use ($reader, &$woken): void {
                    Io::readable($reader);
                    ++$woken;
                });
            }

            Task::pass();

            foreach ($pairs as [, $writer]) {
                fwrite($writer, 'x');
            }
        }, 10);

        expect($woken)->toBe(1_000);
    } finally {
        $pairs = [];

        if ($raised) {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : $hard);
        }
    }
})->skip(PHP_VERSION_ID < 80600, 'The stand-in polls with stream_select.')->skip(!function_exists('posix_setrlimit'), 'It needs the posix extension.');
