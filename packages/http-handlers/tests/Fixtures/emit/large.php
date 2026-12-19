<?php

declare(strict_types=1);

require dirname(__DIR__, 5) . '/vendor/autoload.php';

use PsrComponents\Http\Handlers\Emitter;
use PsrComponents\Http\Message\Response;

new Emitter()->emit(new Response(201, ['X-Kind' => 'large', 'Content-Type' => 'application/octet-stream'], str_repeat('0123456789abcdef', 65536)));
