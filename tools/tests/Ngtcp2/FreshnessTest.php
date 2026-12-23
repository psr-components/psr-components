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

it('reports the release first and then each advisory', function (): void {
    expect(Freshness::problems('1.27.0', ['v1.28.0'], [['id' => 'GHSA-a', 'patched' => '1.27.1'], ['id' => 'GHSA-b', 'patched' => '1.28.0']]))->toHaveCount(3);
});

it('fails closed on an advisory whose fix it cannot read or that the pinned version is below', function (string $patched, array $expected): void {
    expect(Freshness::problems('1.27.0', [], [['id' => 'GHSA-zzzz-zzzz-zzzz', 'patched' => $patched]]))->toBe($expected);
})->with([
    'empty' => ['', ['Advisory GHSA-zzzz-zzzz-zzzz names no fixed version this check can read (""). Read it and decide whether the vendored ngtcp2 1.27.0 must be updated.']],
    'none' => ['none', ['Advisory GHSA-zzzz-zzzz-zzzz names no fixed version this check can read ("none"). Read it and decide whether the vendored ngtcp2 1.27.0 must be updated.']],
    'range above' => ['>= 1.27.1', ['Advisory GHSA-zzzz-zzzz-zzzz affects the vendored ngtcp2 1.27.0; it is fixed in 1.27.1. Run php tools/bin/ngtcp2 update 1.27.1.']],
    'highest of several' => ['1.9.1, 1.28.0', ['Advisory GHSA-zzzz-zzzz-zzzz affects the vendored ngtcp2 1.27.0; it is fixed in 1.28.0. Run php tools/bin/ngtcp2 update 1.28.0.']],
    'highest read numerically' => ['1.9.1, 1.27.1', ['Advisory GHSA-zzzz-zzzz-zzzz affects the vendored ngtcp2 1.27.0; it is fixed in 1.27.1. Run php tools/bin/ngtcp2 update 1.27.1.']],
    'exactly pinned' => ['1.27.0', []],
    'all below pinned' => ['1.9.1, 1.22.1', []],
    'range below' => ['>= 1.22.1', []],
]);

it('maps every advisory and every vulnerability, with an empty string where there is no fix', function (): void {
    expect(Freshness::advisories([[
        ['ghsa_id' => 'GHSA-a', 'vulnerabilities' => [['patched_versions' => '1.22.1'], ['patched_versions' => null], ['package' => []]]],
        ['ghsa_id' => 'GHSA-b', 'vulnerabilities' => []],
    ], [
        ['ghsa_id' => 'GHSA-c', 'vulnerabilities' => [['patched_versions' => ' 1.9.1 ']]],
    ], []]))->toBe([
        ['id' => 'GHSA-a', 'patched' => '1.22.1'],
        ['id' => 'GHSA-a', 'patched' => ''],
        ['id' => 'GHSA-a', 'patched' => ''],
        ['id' => 'GHSA-b', 'patched' => ''],
        ['id' => 'GHSA-c', 'patched' => ' 1.9.1 '],
    ]);
});

it('rejects an advisory payload it cannot read in full', function (mixed $payload, string $message): void {
    expect(fn() => Freshness::advisories($payload))->toThrow(RuntimeException::class, $message);
})->with([
    'not an array' => [null, 'is not a list of pages'],
    'an object' => [['message' => 'Not Found'], 'is not a list of pages'],
    'page not a list' => [['x'], 'page 0 is not a list'],
    'page is an object' => [[['a' => 1]], 'page 0 is not a list'],
    'entry not an array' => [[['x']], 'entry 0 of page 0 is not an object'],
    'no ghsa_id' => [[[['vulnerabilities' => []]]], 'entry 0 of page 0 has no ghsa_id'],
    'ghsa_id not a string' => [[[['ghsa_id' => 7, 'vulnerabilities' => []]]], 'entry 0 of page 0 has no ghsa_id'],
    'vulnerabilities missing' => [[[['ghsa_id' => 'GHSA-a']]], 'GHSA-a has no list of vulnerabilities'],
    'vulnerabilities not a list' => [[[['ghsa_id' => 'GHSA-a', 'vulnerabilities' => 'x']]], 'GHSA-a has no list of vulnerabilities'],
    'vulnerability not an array' => [[[['ghsa_id' => 'GHSA-a', 'vulnerabilities' => ['x']]]], 'GHSA-a lists a vulnerability that is not an object'],
    'patched not a string' => [[[['ghsa_id' => 'GHSA-a', 'vulnerabilities' => [['patched_versions' => 1.5]]]]], 'GHSA-a has a patched_versions that is not a string'],
]);

it('reads release tags one per line', function (): void {
    expect(Freshness::tags("v1.27.0\n\n v1.26.0 \r\nv1.9.1\n"))->toBe(['v1.27.0', 'v1.26.0', 'v1.9.1'])
        ->and(Freshness::tags(''))->toBe([]);
});
