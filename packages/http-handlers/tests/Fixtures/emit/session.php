<?php

declare(strict_types=1);

require dirname(__DIR__, 5) . '/vendor/autoload.php';

use PsrComponents\Http\Handlers\Emitter;
use PsrComponents\Http\Message\Response;

session_start();

new Emitter()->emit(new Response(200, ['Set-Cookie' => ['a=1', 'b=2'], 'Content-Type' => 'application/json'], '{"ok":true}'));
