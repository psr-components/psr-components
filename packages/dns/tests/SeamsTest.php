<?php

declare(strict_types=1);

use PsrComponents\Dns\Tests\Support\Seams;

$resetBefore = null;

it('runs the beforeEach hook of the root Pest.php', function () use (&$resetBefore): void {
    expect(Seams::$fixed)->toBeGreaterThanOrEqual(1);
    $resetBefore = Seams::$reset;
});

it('runs the afterEach hook of the root Pest.php', function () use (&$resetBefore): void {
    expect(Seams::$reset)->toBe($resetBefore + 1);
});
