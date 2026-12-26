<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80_600) {
    require_once __DIR__ . '/Duration.php';
    require_once __DIR__ . '/Event.php';
    require_once __DIR__ . '/StreamPollHandle.php';
    require_once __DIR__ . '/Watcher.php';
    require_once __DIR__ . '/Context.php';
    require_once __DIR__ . '/FailedPollOperationException.php';
    require_once __DIR__ . '/FailedHandleAddException.php';
    require_once __DIR__ . '/FailedPollWaitException.php';
    require_once __DIR__ . '/InactiveWatcherException.php';
    require_once __DIR__ . '/InvalidHandleException.php';
}
