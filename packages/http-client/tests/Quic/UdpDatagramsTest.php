<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Descriptors;
use PsrComponents\Http\Client\Tests\Support\Quic\ClientSocket;
use PsrComponents\Http\Client\Tests\Support\Quic\CountingUdp;
use PsrComponents\Http\Client\Tests\Support\Quic\NoAddress;

it('opens a socket to an IPv6 address it is handed without brackets', function (): void {
    $peer = @stream_socket_server('udp://[::1]:0', $code, $message, STREAM_SERVER_BIND);

    if ($peer === false) {
        $this->markTestSkipped('this system has no IPv6 loopback');
    }

    $name = (string) stream_socket_get_name($peer, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    $datagrams = UdpDatagrams::open('::1', $port);
    $datagrams->send('ping');
    usleep(20_000);
    $received = (string) stream_socket_recvfrom($peer, 64);
    $remote = stream_socket_get_name(ClientSocket::of($datagrams), true);
    $datagrams->close();
    fclose($peer);

    expect([$received, $remote])->toBe(['ping', '[::1]:' . $port]);
});

it('fails as Connect naming the address when the system cannot use an address, a zone no interface has, since it is handed no name', function (): void {
    $failure = null;

    try {
        UdpDatagrams::open('fe80::1%zz9', 443)->close();
    } catch (Failure $caught) {
        $failure = $caught;
    }

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toContain('fe80::1%zz9');
});

it('refuses a name handed to it as the address before it opens a socket, so nothing reaches localhost on either loopback', function (): void {
    $udp = CountingUdp::start();
    $failure = null;

    try {
        UdpDatagrams::open('localhost', $udp->port)->send('ping');
    } catch (Failure $caught) {
        $failure = $caught;
    }

    usleep(50_000);

    expect([$failure?->failure, $failure?->getMessage(), $udp->received()])->toBe([NetworkFailure::Connect, NoAddress::handed('localhost'), 0]);
});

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
