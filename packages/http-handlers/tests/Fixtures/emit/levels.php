<?php

declare(strict_types=1);

require dirname(__DIR__, 5) . '/vendor/autoload.php';

use PsrComponents\Http\Handlers\Emitter;
use PsrComponents\Http\Handlers\Tests\Fixtures\OneWayStream;
use PsrComponents\Http\Message\Response;

ob_start();

new Emitter()->emit(new Response(200, body: new OneWayStream(static fn(): string => 'levels=' . ob_get_level())));
