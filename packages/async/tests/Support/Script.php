<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use RuntimeException;

final class Script
{
    /** @return array{int, string, string} */
    public static function run(string $body): array
    {
        $file = tempnam(sys_get_temp_dir(), 'async-script-');

        if ($file === false) {
            throw new RuntimeException('No temporary file for the script.');
        }

        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\nrequire " . var_export($autoload, true) . ";\n\nuse PsrComponents\\Async\\Scope;\nuse PsrComponents\\Async\\Task;\n\n" . $body . "\n");

        try {
            $process = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

            if ($process === false) {
                throw new RuntimeException('The script could not be started.');
            }

            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return [proc_close($process), $stdout, $stderr];
        } finally {
            unlink($file);
        }
    }
}
