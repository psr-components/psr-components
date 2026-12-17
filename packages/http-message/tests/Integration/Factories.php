<?php

declare(strict_types=1);

use PsrComponents\Http\Factory\HttpFactory;

if (!defined('URI_FACTORY')) {
    define('URI_FACTORY', HttpFactory::class);
    define('STREAM_FACTORY', HttpFactory::class);
    define('UPLOADED_FILE_FACTORY', HttpFactory::class);
}
