<?php

declare(strict_types=1);

use PsrComponents\EventDispatcher\Tests\Fixtures\OrderPlaced;

function runFakeDispatcherProbe(string $test): array
{
    $root = dirname(__DIR__, 4);
    $process = proc_open(
        [
            PHP_BINARY,
            $root . '/vendor/bin/phpunit',
            '--no-configuration',
            '--bootstrap', $root . '/vendor/autoload.php',
            '--fail-on-risky',
            '--colors=never',
            '--filter', $test,
            dirname(__DIR__) . '/Fixtures/FakeDispatcherProbe.php',
        ],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    return [proc_close($process), (string) $output];
}

it('counts a passing fake assertion so PHPUnit does not flag the test as risky', function (): void {
    [$exit, $output] = runFakeDispatcherProbe('testPassingAssertion');

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('OK (1 test, 1 assertion)');
});

it('reports a failing fake assertion as a PHPUnit failure, not an error', function (): void {
    [$exit, $output] = runFakeDispatcherProbe('testFailingAssertion');

    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('Failures: 1')
        ->and($output)->toContain('Expected ' . OrderPlaced::class . ' to be dispatched. Nothing was dispatched.')
        ->and($output)->not->toContain('Errors:');
});
