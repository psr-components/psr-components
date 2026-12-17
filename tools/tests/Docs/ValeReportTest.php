<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\ValeReport;

function valeAlert(int $line, int $column, string $check, string $message): array
{
    return ['Line' => $line, 'Span' => [$column, $column + 4], 'Check' => $check, 'Message' => $message, 'Severity' => 'warning'];
}

it('formats every alert as a line, sorted by path, line and column', function (): void {
    $json = json_encode([
        'packages/clock/README.md' => [valeAlert(91, 4, 'Google.Headings', 'Use sentence case.')],
        'README.md' => [
            valeAlert(34, 91, 'Google.OxfordComma', 'Use the Oxford comma.'),
            valeAlert(24, 37, 'Google.WordListCase', "Use 'preceding' instead of 'above'."),
            valeAlert(24, 5, 'Google.Exclamation', 'Avoid exclamation points.'),
        ],
    ], JSON_THROW_ON_ERROR);

    expect(ValeReport::fromJson($json))->toBe([
        'README.md:24:5 Google.Exclamation Avoid exclamation points.',
        "README.md:24:37 Google.WordListCase Use 'preceding' instead of 'above'.",
        'README.md:34:91 Google.OxfordComma Use the Oxford comma.',
        'packages/clock/README.md:91:4 Google.Headings Use sentence case.',
    ]);
});

it('reports nothing for a clean run', function (): void {
    expect(ValeReport::fromJson('{}'))->toBe([]);
});

it('rejects output that is not Vale JSON', function (string $output): void {
    expect(fn() => ValeReport::fromJson($output))->toThrow(RuntimeException::class, 'Vale did not return a JSON report: ' . substr($output, 0, 200));
})->with([
    'not json' => 'E100 [.vale.ini not found] Runtime error',
    'not an object' => '[1, 2]',
    'long output' => str_repeat('x', 300),
    'alerts not a list' => '{"README.md": 1}',
    'alert without a line' => '{"README.md": [{"Check": "Vale.Terms"}]}',
]);
