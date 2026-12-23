<?php

declare(strict_types=1);

use PsrComponents\Tools\Ngtcp2\Freshness;

it('reports a newer release and an advisory the pinned version is open to', function (): void {
    expect(Freshness::problems('1.27.0', ['v1.27.0', 'v1.26.0'], [['id' => 'GHSA-f523-465f-8c8f', 'patched' => '1.22.1']]))->toBe([])
        ->and(Freshness::problems('1.27.0', ['v1.28.0', 'v1.27.0'], []))->toBe(['ngtcp2 1.28.0 is out and 1.27.0 is vendored. Run php tools/bin/ngtcp2 update 1.28.0, then build and test the extension.'])
        ->and(Freshness::problems('1.27.0', ['v1.27.0'], [['id' => 'GHSA-xxxx-xxxx-xxxx', 'patched' => '1.27.1']]))->toBe(['Advisory GHSA-xxxx-xxxx-xxxx affects the vendored ngtcp2 1.27.0; it is fixed in 1.27.1. Run php tools/bin/ngtcp2 update 1.27.1.']);
});

it('ignores tags that are not plain releases', function (): void {
    expect(Freshness::problems('1.27.0', ['v1.28.0-rc1', 'nightly', 'v2.0', '1.30.0', 'v1.27.0'], []))->toBe([]);
});

it('compares versions numerically', function (): void {
    expect(Freshness::problems('1.9.1', ['v1.27.0', 'v1.9.1'], []))->toBe(['ngtcp2 1.27.0 is out and 1.9.1 is vendored. Run php tools/bin/ngtcp2 update 1.27.0, then build and test the extension.'])
        ->and(Freshness::problems('1.27.0', ['v1.9.1', 'v1.27.0'], [['id' => 'GHSA-4gmv-gf46-r4g5', 'patched' => '1.9.1']]))->toBe([]);
});

it('skips an advisory with no patched release to update to', function (): void {
    expect(Freshness::problems('1.27.0', [], [['id' => 'GHSA-yyyy-yyyy-yyyy', 'patched' => '']]))->toBe([]);
});

it('reports the release first and then each advisory', function (): void {
    expect(Freshness::problems('1.27.0', ['v1.28.0'], [['id' => 'GHSA-a', 'patched' => '1.27.1'], ['id' => 'GHSA-b', 'patched' => '1.28.0']]))->toHaveCount(3);
});
