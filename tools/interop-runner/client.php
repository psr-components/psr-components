<?php

declare(strict_types=1);

use PsrComponents\Tools\InteropRunner\Client;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

exit(new Client(static function (string $line): void {
    fwrite(STDERR, $line . "\n");
})->run(getenv()));
