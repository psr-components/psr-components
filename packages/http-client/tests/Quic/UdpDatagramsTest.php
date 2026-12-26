<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Descriptors;

it('fails loudly when its socket is numbered beyond what stream_select() can watch', function (): void {
    $failure = Descriptors::high(static function (): ?Failure {
        $datagrams = UdpDatagrams::open('127.0.0.1', 9);

        try {
            $datagrams->receive();
        } catch (Failure $caught) {
            return $caught;
        } finally {
            $datagrams->close();
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toBe('the UDP socket of this QUIC connection has descriptor 1024 or higher, which is beyond what stream_select() can watch, and the PHP QUIC transport checks its socket with stream_select() on every PHP version. Keep fewer files and sockets open, or set http3: Http3::Off');
});
