<?php

declare(strict_types=1);

use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\Io\Resolvers;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tests\Support\ThrowingCache;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Request;

it('rejects options it cannot honour', function (Closure $make, string $option, string $message): void {
    expect($make)->toThrow(function (InvalidOption $error) use ($option, $message): void {
        expect($error->option)->toBe($option)
            ->and($error->getMessage())->toBe($message);
    });
})->with([
    'zero timeout' => [fn(): Client => new Client(timeout: 0), 'timeout', 'The timeout option must be greater than 0; got 0. Pass a number of seconds, such as 30.'],
    'negative timeout' => [fn(): Client => new Client(timeout: -1), 'timeout', 'The timeout option must be greater than 0; got -1. Pass a number of seconds, such as 30.'],
    'zero connect timeout' => [fn(): Client => new Client(connectTimeout: 0), 'connectTimeout', 'The connectTimeout option must be greater than 0; got 0. Pass a number of seconds, such as 10.'],
    'infinite timeout' => [fn(): Client => new Client(timeout: INF), 'timeout', 'The timeout option must be a finite number of seconds; got INF. Pass a number of seconds, such as 30.'],
    'NAN timeout' => [fn(): Client => new Client(timeout: NAN), 'timeout', 'The timeout option must be a finite number of seconds; got NAN. Pass a number of seconds, such as 30.'],
    'infinite connect timeout' => [fn(): Client => new Client(connectTimeout: INF), 'connectTimeout', 'The connectTimeout option must be a finite number of seconds; got INF. Pass a number of seconds, such as 10.'],
    'zero connectionsPerOrigin' => [fn(): Client => new Client(connectionsPerOrigin: 0), 'connectionsPerOrigin', 'The connectionsPerOrigin option must be 1 or more; got 0. Pass how many connections one origin may have open, such as 6.'],
    'negative maxBodySize' => [fn(): Client => new Client(maxBodySize: -1), 'maxBodySize', 'The maxBodySize option must be 0 or more; got -1. Pass null for no limit.'],
    'zero maxCompressionRatio' => [fn(): Client => new Client(maxCompressionRatio: 0), 'maxCompressionRatio', 'The maxCompressionRatio option must be 1 or more; got 0. Pass null for no limit.'],
    'credentialHeaders with a value that is not a string' => [fn(): Client => new Client(credentialHeaders: ['X-Ovh-Consumer', 42]), 'credentialHeaders', "The credentialHeaders option must hold only header names; item 1 is int. Pass a list of strings, such as ['X-JFrog-Art-Api']."],
    'credentialHeaders with a name that is not a token' => [fn(): Client => new Client(credentialHeaders: ['X Api']), 'credentialHeaders', "The credentialHeaders option must hold only header names; item 0, \"X Api\", is not a valid token. Use only letters, digits and !#$%&'*+-.^_`|~."],
    'credentialHeaders with an empty name' => [fn(): Client => new Client(credentialHeaders: ['']), 'credentialHeaders', "The credentialHeaders option must hold only header names; item 0, \"\", is not a valid token. Use only letters, digits and !#$%&'*+-.^_`|~."],
    'negative redirects' => [fn(): Client => new Client(redirects: -1), 'redirects', 'The redirects option must be 0 or more; got -1. Pass 0 to return redirects instead of following them.'],
]);

it('accepts its defaults and a redirect limit of zero', function (): void {
    expect(new Client())->toBeInstanceOf(Client::class)
        ->and(new Client(redirects: 0, timeout: 0.5, connectTimeout: 0.25))->toBeInstanceOf(Client::class);
});

it('takes any ResolverInterface as resolver, and the process\'s shared one when none is given', function (): void {
    $fake = new FakeResolver();
    $resolver = new ReflectionProperty(Client::class, 'resolver');

    expect($resolver->getValue(new Client(resolver: $fake)))->toBe($fake)
        ->and($resolver->getValue(new Client()))->toBe(Resolvers::shared())
        ->and($resolver->getValue(new Client()))->toBe(Resolvers::shared());
});

it('builds an Http3::Only client on this PHP', function (): void {
    expect(new Client(http3: Http3::Only))->toBeInstanceOf(Client::class);
});

it('refuses Http3::Only when ext-openssl lacks what QUIC needs', function (): void {
    $detected = new ReflectionProperty(Capabilities::class, 'detected');
    $previous = $detected->getValue();
    $detected->setValue(null, new Capabilities(['aes-128-gcm', 'aes-128-ecb'], true, true, false, true));

    try {
        expect(fn(): Client => new Client(http3: Http3::Only))->toThrow(function (InvalidOption $error): void {
            expect($error->option)->toBe('http3')
                ->and($error->getMessage())->toBe('The http3 option needs RSA-PSS signature verification from ext-openssl, which this PHP build lacks. Use a PHP built against OpenSSL 3 or later, or pass Http3::Off.');
        })
            ->and(new Client())->toBeInstanceOf(Client::class);
    } finally {
        $detected->setValue(null, $previous);
    }
});

it('sends UDP datagrams with Http3::Only and never with Http3::Off', function (Http3 $http3, NetworkFailure $failure, int $readable): void {
    $udp = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $name = (string) stream_socket_get_name($udp, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    $read = [$udp];
    $none = null;

    try {
        expect(fn() => new Client(connectTimeout: 0.5, http3: $http3)->sendRequest(new Request('GET', 'https://127.0.0.1:' . $port . '/')))->toThrow(function (NetworkError $error) use ($failure): void {
            expect($error->failure)->toBe($failure);
        })
            ->and(stream_select($read, $none, $none, 0, 200_000))->toBe($readable);
    } finally {
        fclose($udp);
    }
})->with([
    'Http3::Off' => [Http3::Off, NetworkFailure::Connect, 0],
    'Http3::Only' => [Http3::Only, NetworkFailure::Connect, 1],
]);

it('builds an Http3::Negotiate client even where Http3::Only throws', function (): void {
    $detected = new ReflectionProperty(Capabilities::class, 'detected');
    $previous = $detected->getValue();
    $detected->setValue(null, new Capabilities(['aes-128-gcm', 'aes-128-ecb'], true, true, false, true));

    try {
        expect(fn(): Client => new Client(http3: Http3::Only))->toThrow(InvalidOption::class)
            ->and(new Client(http3: Http3::Negotiate))->toBeInstanceOf(Client::class);
    } finally {
        $detected->setValue(null, $previous);
    }

    expect(new Client(http3: Http3::Negotiate))->toBeInstanceOf(Client::class);
});

it('accepts altSvc with Http3::Off and Http3::Only and never touches it', function (Http3 $http3, Closure $start): void {
    $cache = new ThrowingCache(new Error('the altSvc cache was used'));

    try {
        [$uri, $tls] = $start();
        $response = new Client(tls: $tls, http3: $http3, altSvc: $cache)->sendRequest(new Request('GET', $uri));
    } finally {
        TestServer::stopAll();
        H3Server::stopAll();
    }

    expect($response->getStatusCode())->toBe(200);
})->with([
    'Http3::Off' => [Http3::Off, static function (): array {
        $server = TestServer::start([[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, ['alt-svc' => 'h3=":443"']))]], tls: true, alpn: ['h2', 'http/1.1'], ipAddress: true);

        return ['https://127.0.0.1:' . $server->port() . '/', new Tls(caFile: Certificates::authority()['caFile'])];
    }],
    'Http3::Only' => [Http3::Only, static function (): array {
        $server = H3Server::start([H3Reply::response(200, ['alt-svc' => 'h3=":443"'])]);

        return [$server->uri(), $server->tls()];
    }],
]);
