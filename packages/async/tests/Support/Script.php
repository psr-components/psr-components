<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use RuntimeException;

final class Script
{
    /** @return array{int, string, string} */
    public static function run(string $body): array
    {
        $file = self::temporary();
        $stdout = self::temporary();
        $stderr = self::temporary();
        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\nrequire " . var_export($autoload, true) . ";\n\nuse PsrComponents\\Async\\Scope;\nuse PsrComponents\\Async\\Task;\n\n" . $body . "\n");

        try {
            $process = proc_open([PHP_BINARY, $file], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes);

            if ($process === false) {
                throw new RuntimeException('The script could not be started.');
            }

            $status = proc_close($process);

            return [$status, (string) file_get_contents($stdout), (string) file_get_contents($stderr)];
        } finally {
            unlink($file);
            unlink($stdout);
            unlink($stderr);
        }
    }

    private static function temporary(): string
    {
        return tempnam(sys_get_temp_dir(), 'async-script-') ?: throw new RuntimeException('No temporary file for the script.');
    }
}
