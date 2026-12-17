<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__ . '/packages', __DIR__ . '/tools/src'])
    ->withSkip([__DIR__ . '/packages/*/tests/*', __DIR__ . '/tools/tests/*'])
    ->withPhpSets(php85: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        codingStyle: true,
    );
