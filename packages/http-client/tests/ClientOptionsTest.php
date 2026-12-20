<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\InvalidOption;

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
