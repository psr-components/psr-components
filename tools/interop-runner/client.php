<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
use PsrComponents\Tools\InteropRunner\Client;

require __DIR__ . '/vendor/autoload.php';

exit(new Client(static function (string $line): void {
    fwrite(STDERR, $line . "\n");
}, extension: Engine::loaded())->run(getenv()));
