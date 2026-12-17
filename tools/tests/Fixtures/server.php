<?php

declare(strict_types=1);

$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);

match ($path) {
    '/ok' => http_response_code(200),
    '/missing' => http_response_code(404),
    '/moved' => header('Location: /ok', true, 301),
    '/get-only' => http_response_code('HEAD' === $_SERVER['REQUEST_METHOD'] ? 405 : 200),
    default => http_response_code(500),
};
