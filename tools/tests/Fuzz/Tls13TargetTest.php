<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Tls13\Completed;
use PsrComponents\Http\Client\Internal\Tls13\Epoch;
use PsrComponents\Http\Client\Internal\Tls13\KeyShare;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Tools\Fuzz\Tls13Client;

$root = dirname(__DIR__, 3);

$load = static function () use ($root): Config {
    $config = new Config();
    (static function () use ($config, $root): void {
        require $root . '/tools/fuzz/tls13.php';
    })();

    return $config;
};

it('is a target the fuzz command accepts', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/bin/fuzz') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('tls13');
});

it('lets only a handshake failure end an input and rejects nothing in its seeds', function () use ($root, $load): void {
    $config = $load();
    $seeds = glob($root . '/tools/fuzz/corpus/tls13/*');

    expect($config->allowedExceptions)->toBe([])
        ->and($seeds)->toBeArray()->not->toBeEmpty();

    $inputs = [...array_map(static fn(string $seed): string => (string) file_get_contents($seed), (array) $seeds), '', "\x00", "\x78\x02\x00\x00\x05", str_repeat("\xff", 64)];
    $runs = 0;

    try {
        foreach ($inputs as $input) {
            ($config->target)($input);
            ++$runs;
        }
    } finally {
        restore_error_handler();
    }

    expect($runs)->toBe(count($inputs));
});

it('derives the same secrets on both runs after a retry for secp256r1', function () use ($load): void {
    $config = $load();
    $server = new Tls13Server();
    $clientHello = Tls13Server::client()->start();
    $input = "\x00" . $server->helloRetryRequest($clientHello, NamedGroup::Secp256r1) . $server->serverHello($clientHello, NamedGroup::Secp256r1);

    $runs = 0;

    try {
        while ($runs < 3) {
            ($config->target)($input);
            ++$runs;
        }
    } finally {
        restore_error_handler();
    }

    expect($runs)->toBe(3);
});

it('seeds the RFC 8448 flight and a flight the target completes, whole and message by message', function () use ($root): void {
    $seeds = [];

    foreach ((array) glob($root . '/tools/fuzz/corpus/tls13/*') as $path) {
        $seeds[basename((string) $path)] = (string) file_get_contents((string) $path);
    }

    $flights = [
        'rfc8448' => ['0-02', '1-08', '2-0b', '3-0f', '4-14'],
        'ours' => ['0-02', '1-08', '2-0b', '3-0f', '4-14', '5-04'],
    ];

    expect(array_keys($seeds))->toEqualCanonicalizing([
        ...array_map(static fn(string $suffix): string => 'rfc8448-' . $suffix, $flights['rfc8448']),
        ...array_map(static fn(string $suffix): string => 'ours-' . $suffix, $flights['ours']),
        'rfc8448-flight',
        'ours-flight',
        'ours-retry-secp256r1',
        'ours-retry-oversized-cookie',
    ]);

    foreach ($flights as $prefix => $suffixes) {
        $messages = [];

        foreach ($suffixes as $index => $suffix) {
            $seed = $seeds[$prefix . '-' . $suffix];

            expect(ord($seed[0]))->toBe(min($index, 1) + intdiv($index, 5))
                ->and(bin2hex($seed[1]))->toBe(substr($suffix, 2));

            $messages[] = substr($seed, 1);
        }

        expect($seeds[$prefix . '-flight'])->toBe("\x78" . implode('', $messages));
    }

    $client = Tls13Client::create(KeyShare::generate(NamedGroup::Secp256r1));
    $client->start();
    $events = [
        ...$client->receive(Epoch::Initial, substr($seeds['ours-0-02'], 1)),
        ...$client->receive(Epoch::Handshake, implode('', array_map(static fn(string $suffix): string => substr($seeds['ours-' . $suffix], 1), ['1-08', '2-0b', '3-0f', '4-14']))),
        ...$client->receive(Epoch::Application, substr($seeds['ours-5-04'], 1)),
    ];

    expect(end($events))->toEqual(new Completed('h3', Tls13Server::SERVER_PARAMETERS));
});

it('regenerates its seeds with tools/fuzz/seeds.php', function () use ($root): void {
    $directory = sys_get_temp_dir() . '/psr-components-seeds-tls13-' . getmypid();
    mkdir($directory, 0o700);

    try {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' tls13 ' . escapeshellarg($directory) . ' 2>&1', $output, $status);
        $generated = array_map(basename(...), (array) glob($directory . '/*'));
        $committed = array_map(basename(...), (array) glob($root . '/tools/fuzz/corpus/tls13/*'));
        $rfc8448 = array_values(array_filter($committed, static fn(string $name): bool => str_starts_with($name, 'rfc8448-')));

        expect($status)->toBe(0, implode("\n", $output))
            ->and($generated)->toBe($committed)
            ->and(array_map(static fn(string $name): string => (string) file_get_contents($directory . '/' . $name), $rfc8448))
            ->toBe(array_map(static fn(string $name): string => (string) file_get_contents($root . '/tools/fuzz/corpus/tls13/' . $name), $rfc8448));
    } finally {
        array_map(unlink(...), (array) glob($directory . '/*'));
        rmdir($directory);
    }
});

it('names its targets when the seed generator gets none', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('tls13|x509');
});
