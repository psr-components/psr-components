<?php

declare(strict_types=1);

use PsrComponents\Tools\InteropRunner\Client;

require __DIR__ . '/vendor/autoload.php';

exit(new Client(static function (string $line): void {
    fwrite(STDERR, $line . "\n");
})->run(getenv()));
