<?php

declare(strict_types=1);

use PsrComponents\Dns\Tests\Support\Seams;

pest()->beforeEach(function (): void {
    Seams::fix();
})->afterEach(function (): void {
    Seams::reset();
})->in('../packages/dns/tests');
