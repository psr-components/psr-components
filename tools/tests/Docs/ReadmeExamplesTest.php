<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\PhpExamples;

function temporaryFile(string $extension): string
{
    $path = sys_get_temp_dir() . '/psr-components-' . bin2hex(random_bytes(6)) . '.' . $extension;
    $GLOBALS['psr-components-temporary-files'][] = $path;

    return $path;
}

afterEach(function (): void {
    foreach ($GLOBALS['psr-components-temporary-files'] ?? [] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }

    $GLOBALS['psr-components-temporary-files'] = [];
});

it('extracts each php block keyed by file and fence line', function (): string {
    $path = temporaryFile('md');
    file_put_contents($path, implode("\n", [
        '# Title',
        '',
        '```php',
        'echo 1;',
        '```',
        '',
        '```bash',
        'ls',
        '```',
        '',
        '```php',
        '<?php',
        '',
        'echo 2;',
        '```',
        '',
    ]));

    expect(PhpExamples::fromMarkdown($path))->toBe([
        "{$path}:3" => "<?php\necho 1;\n",
        "{$path}:11" => "<?php\n\necho 2;\n",
    ]);

    return $path;
});

it('removes temporary files after each test', function (string $path): void {
    expect(file_exists($path))->toBeFalse();
})->depends('it extracts each php block keyed by file and fence line');

it('returns nothing for a file without php blocks', function (): void {
    $path = temporaryFile('md');
    file_put_contents($path, "# Title\n\nNo code here.\n");

    expect(PhpExamples::fromMarkdown($path))->toBe([]);
});

dataset('readme examples', function (): array {
    $root = dirname(__DIR__, 3);
    $examples = [];

    foreach (['README.md', ...array_map(fn(string $path): string => substr($path, strlen($root) + 1), glob($root . '/packages/*/README.md') ?: [])] as $readme) {
        foreach (PhpExamples::fromMarkdown($root . '/' . $readme) as $key => $code) {
            $examples[substr($key, strlen($root) + 1)] = [$code];
        }
    }

    return $examples;
});

it('has valid PHP in every README example', function (string $code): void {
    $file = temporaryFile('php');
    file_put_contents($file, $code);
    $process = proc_open([PHP_BINARY, '-l', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    expect(proc_close($process))->toBe(0, (string) $output);
})->with('readme examples');
