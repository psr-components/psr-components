<?php

declare(strict_types=1);

require dirname(__DIR__, 5) . '/vendor/autoload.php';

use PsrComponents\Http\Handlers\Emitter;
use PsrComponents\Http\Message\Response;

echo 'stray';

try {
    new Emitter()->emit(new Response(200, body: 'never'));
} catch (Throwable $exception) {
    echo ' ', $exception::class;
}
