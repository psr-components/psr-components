<?php

declare(strict_types=1);

if (!extension_loaded('psr_http')) {
    require_once __DIR__ . '/Quic/Exception.php';
    require_once __DIR__ . '/Quic/Connection.php';
}
