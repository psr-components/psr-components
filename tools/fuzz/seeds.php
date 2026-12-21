<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\HandshakeType;
use PsrComponents\Http\Client\Internal\Tls13\KeyShare;
use PsrComponents\Http\Client\Internal\Tls13\Messages;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tests\Tls13\Rfc8448;
use PsrComponents\Tools\Fuzz\Tls13Client;

require __DIR__ . '/../../vendor/autoload.php';

/**
 * @param list<string> $messages
 *
 * @return array<string, string>
 */
function flightSeeds(string $prefix, array $messages): array
{
    $seeds = [];

    foreach ($messages as $index => $message) {
        $seeds[sprintf('%s-%d-%02x', $prefix, $index, ord($message[0]))] = \chr(match (true) {
            $index === 0 => 0,
            $index < 5 => 1,
            default => 2,
        }) . $message;
    }

    $seeds[$prefix . '-flight'] = "\x78" . implode('', $messages);

    return $seeds;
}

/** @return list<string> */
function flightMessages(string $flight): array
{
    return array_map(static fn(array $message): string => Tls13Server::message($message[0], $message[1]), Messages::split($flight));
}

/** @return array<string, string> */
function tls13Seeds(): array
{
    $rfc8448 = array_map(static fn(string $hex): string => (string) hex2bin($hex), [
        Rfc8448::SERVER_HELLO,
        Rfc8448::ENCRYPTED_EXTENSIONS,
        Rfc8448::CERTIFICATE,
        Rfc8448::CERTIFICATE_VERIFY,
    ]);
    $rfc8448[] = Tls13Server::message(HandshakeType::Finished, (string) hex2bin(Rfc8448::SERVER_VERIFY_DATA));
    $secp256r1 = KeyShare::generate(NamedGroup::Secp256r1);
    $server = new Tls13Server();
    $hello = $server->serverHello(Tls13Client::create($secp256r1)->start());
    $retry = new Tls13Server();
    $clientHello = Tls13Client::create($secp256r1)->start();

    return [
        ...flightSeeds('rfc8448', $rfc8448),
        ...flightSeeds('ours', [$hello, ...flightMessages($server->flight()), Tls13Server::ticket()]),
        'ours-retry-secp256r1' => "\x00" . $retry->helloRetryRequest($clientHello, NamedGroup::Secp256r1) . $retry->serverHello($clientHello, NamedGroup::Secp256r1),
    ];
}

/** @return array<string, string> */
function x509Seeds(): array
{
    $cases = Certificates::validation();
    $seeds = [
        'intermediate' => $cases['leaf from an intermediate']['chain'][1],
        'intermediate-name-constrained' => $cases['name-constrained leaf']['chain'][1],
    ];

    foreach (['1024-bit RSA leaf', 'common name only', 'indefinite-length subjectAltName', 'IP host against a DNS name', 'IPv4 host', 'leaf from an intermediate', 'leaf from the root', 'name-constrained leaf', 'subjectAltName longer than its extension', 'subjectAltName with a truncated length', 'subjectAltName with trailing bytes', 'trailing-dot name', 'wildcard leftmost'] as $name) {
        $seeds['leaf-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-')] = $cases[$name]['chain'][0];
    }

    foreach ([
        'san-comma-in-name' => '300c820a612c20444e533a622e63',
        'san-dns-and-email' => '3013820f616c6c6f7765642e6578616d706c658100',
        'san-high-tag' => '30049f1f0161',
        'san-ip-wrong-length' => '3006870201028200',
        'san-long-form' => '308180' . str_repeat('820f616c6c6f7765642e6578616d706c65', 7) . '820d6162636465666768696a6b6c6d',
        'san-nul-in-name' => '30058203610062',
        'san-unknown-tag' => '30028900',
    ] as $name => $value) {
        $seeds[$name] = Certificates::withSubjectAltName((string) hex2bin($value));
    }

    return $seeds;
}

$target = $argv[1] ?? '';
$directory = $argv[2] ?? __DIR__ . '/corpus/' . $target;

if (!in_array($target, ['tls13', 'x509'], true) || !is_dir($directory)) {
    fwrite(STDERR, 'Usage: php tools/fuzz/seeds.php <tls13|x509> [directory]' . PHP_EOL);
    exit(2);
}

$corpus = (string) realpath(__DIR__ . '/corpus');
$resolved = (string) realpath($directory);

if (!str_starts_with($resolved . '/', $corpus . '/') && array_diff(scandir($resolved) ?: [], ['.', '..']) !== []) {
    fwrite(STDERR, sprintf('Refusing to write seeds into %s: it is outside tools/fuzz/corpus and not empty. Pass an empty directory or one under tools/fuzz/corpus.', $directory) . PHP_EOL);
    exit(2);
}

$seeds = $target === 'tls13' ? tls13Seeds() : x509Seeds();

foreach ($seeds as $name => $bytes) {
    file_put_contents($directory . '/' . $name, $bytes);
}

echo sprintf('Wrote %d %s seeds to %s.', count($seeds), $target, $directory), PHP_EOL;
