<?php

declare(strict_types=1);

use PsrComponents\Tools\InteropRunner\Matrix;
use PsrComponents\Tools\InteropRunner\Plan;
use PsrComponents\Tools\Tests\InteropRunner\MatrixFixture;

it('reports nothing when every expected case succeeded', function (): void {
    expect(Matrix::failures(MatrixFixture::results(), Plan::expected()))->toBe([]);
});

it('reports each expected case that failed', function (): void {
    expect(Matrix::failures(MatrixFixture::results(), [...Plan::expected(), 'rebind-port', 'rebind-addr']))->toBe([
        'quic-go/rebind-port: failed',
        'quic-go/rebind-addr: failed',
    ]);
});

it('reports an expected case the Runner marked unsupported', function (): void {
    $results = MatrixFixture::with('http3', 'unsupported');

    expect(Matrix::failures($results, ['handshake', 'http3']))->toBe(['quic-go/http3: unsupported']);
});

it('reports an expected case the Runner skipped', function (): void {
    $results = MatrixFixture::with('retry', null);

    expect(Matrix::failures($results, ['retry']))->toBe(['quic-go/retry: not run']);
});

it('reports an expected case absent from the results', function (): void {
    expect(Matrix::failures(MatrixFixture::results(), ['handshake', 'zerortt']))->toBe(['quic-go/zerortt: missing']);
});

it('reports each server of a run against several', function (): void {
    $results = MatrixFixture::results();
    $results['servers'] = ['quic-go', 'quiche'];
    $results['results'][] = array_map(static fn(array $test): array => ['result' => $test['name'] === 'transfer' ? 'failed' : 'succeeded'] + $test, $results['results'][0]);

    expect(Matrix::failures($results, ['handshake', 'transfer', 'rebind-port']))->toBe([
        'quic-go/rebind-port: failed',
        'quiche/transfer: failed',
    ]);
});

it('rejects results that are not the Runner\'s JSON matrix', function (array $results): void {
    Matrix::failures($results, ['handshake']);
})->throws(UnexpectedValueException::class)->with([
    'no servers' => [['servers' => [], 'clients' => ['psr-components'], 'results' => []]],
    'servers not a list' => [['servers' => 'quic-go', 'clients' => ['psr-components'], 'results' => [[]]]],
    'no clients' => [['servers' => ['quic-go'], 'results' => [[]]]],
    'a pair without results' => [['servers' => ['quic-go'], 'clients' => ['psr-components'], 'results' => []]],
    'a pair whose tests are not a list' => [['servers' => ['quic-go'], 'clients' => ['psr-components'], 'results' => ['handshake']]],
    'a test that is not an object' => [['servers' => ['quic-go'], 'clients' => ['psr-components'], 'results' => [['handshake']]]],
    'a test without a name' => [['servers' => ['quic-go'], 'clients' => ['psr-components'], 'results' => [[['result' => 'succeeded']]]]],
    'a result that is not text' => [['servers' => ['quic-go'], 'clients' => ['psr-components'], 'results' => [[['name' => 'handshake', 'result' => 1]]]]],
]);
