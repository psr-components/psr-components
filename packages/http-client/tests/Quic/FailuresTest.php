<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\NetworkFailure;

it('names a TLS alert it knows and numbers one it does not', function (): void {
    expect(Failures::handshake(48, 'no issuer')->getMessage())->toBe('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x130, TLS alert UnknownCa): no issuer')
        ->and(Failures::handshake(49, 'denied')->getMessage())->toBe('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x131, TLS alert 49): denied')
        ->and(Failures::handshake(48, 'x')->failure)->toBe(NetworkFailure::Tls);
});

it('builds the failures only the extension reports', function (): void {
    expect(Failures::refused(4433, '::1')->getMessage())->toBe('nothing answered on UDP port 4433 at ::1; set http3: Http3::Off if UDP is blocked')
        ->and(Failures::refused(4433, '::1')->failure)->toBe(NetworkFailure::Connect)
        ->and(Failures::dial('::1', 443, 'Network is unreachable')->getMessage())->toBe('Unable to connect to udp://::1:443 (Network is unreachable)')
        ->and(Failures::dial('::1', 443, 'x')->failure)->toBe(NetworkFailure::Connect);
});

it('says that the descriptor limit of the PHP QUIC transport is stream_select()\'s, and where the runtime waits with Io\\Poll instead', function (): void {
    expect(Failures::descriptorLimit()->getMessage())->toBe('the UDP socket of this QUIC connection has descriptor 1024 or higher, which is beyond what stream_select() can watch. Keep fewer files and sockets open, run where the runtime waits with Io\\Poll (PHP 8.6 or later, except on Windows), or set http3: Http3::Off')
        ->and(Failures::descriptorLimit()->failure)->toBe(NetworkFailure::Connect);
});

it('builds a local close and a peer close from plain values', function (): void {
    expect(Failures::local(0x3, 'too much')->getMessage())->toBe('the client closed the QUIC connection with FLOW_CONTROL_ERROR (0x3) because the server broke the protocol: too much Retry the request; if this keeps happening, report it to the server operator.')
        ->and(Failures::peerClosed(false, 0x3, 'too much')->getMessage())->toBe('the server closed the QUIC connection with FLOW_CONTROL_ERROR (0x3): too much. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.');
});
