<?php

declare(strict_types=1);

use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Internal\Cache;
use PsrComponents\Dns\Internal\Config;
use PsrComponents\Dns\Internal\Outcome;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;
use PsrComponents\Dns\Tests\Support\Clients;
use PsrComponents\Dns\Tests\Support\Store;

/** @param list<int> $ttls */
function cacheAnswer(string $name = 'example.com', int $ttl = 60, array $ttls = [300, 60]): Outcome
{
    $records = array_map(static fn(int $seconds, int $at): A => A::of($name, '192.0.2.' . ($at + 1), $seconds), $ttls, array_keys($ttls));

    return new Outcome($name, 1, Source::Server, '192.0.2.53:53', 0.001, $records, true, ttl: $ttl);
}

/** @return list<int> */
function cacheTtls(Outcome $outcome): array
{
    return array_map(static fn(RecordInterface $record): int => $record->ttl, $outcome->records);
}

function cacheScope(string ...$labels): string
{
    $labels = $labels === [] ? ['192.0.2.53 53'] : $labels;
    sort($labels);

    return hash('sha256', implode("\n", $labels));
}

function cacheKey(string $name = 'example.com', int $type = 1): string
{
    return 'dns.' . substr(hash('sha256', cacheScope() . "\0" . $name . "\0" . $type), 0, 40);
}

/**
 * @param list<int> $ttls
 * @return array{v: int, servers: string, name: string, type: int, at: int, expires: int, exists: bool, records: list<array{string, int, int, string}>}
 */
function cacheValue(int $expires, string $name = 'example.com', int $type = 1, ?int $at = null, array $ttls = [300]): array
{
    return ['v' => 1, 'servers' => cacheScope(), 'name' => $name, 'type' => $type, 'at' => $at ?? $expires - 60, 'expires' => $expires, 'exists' => true, 'records' => array_map(static fn(int $ttl): array => ['example.com', 1, $ttl, base64_encode("\xc0\x00\x02\x01")], $ttls)];
}

it('keeps an answer for its smallest TTL and returns the time that remains', function (): void {
    $clock = new FakeClock('2027-01-01 00:00:00.700');
    $cache = new Cache(Clients::config(), $clock);
    $cache->put(cacheAnswer());
    $clock->advance(59);
    $hit = $cache->get('EXAMPLE.com', 1);
    $clock->advance(1);

    expect([$hit?->source, $hit?->server, $hit?->exists, $hit?->failure, $hit?->ttl, $hit === null ? null : cacheTtls($hit)])->toBe([Source::Cache, null, true, null, 1, [241, 1]])
        ->and(array_map(static fn(RecordInterface $record): string => $record->data, $hit->records ?? []))->toBe(["\xc0\x00\x02\x01", "\xc0\x00\x02\x02"])
        ->and($cache->get('example.com', 1))->toBeNull();
});

it('keeps a negative answer with no records and its exists for the 300 s it was given', function (bool $exists): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $cache = new Cache(Clients::config(), $clock);
    $cache->put(new Outcome('missing.example', 28, Source::Server, '192.0.2.53:53', 0.001, [], $exists, ttl: 300));
    $clock->advance(299);
    $hit = $cache->get('missing.example', 28);
    $clock->advance(1);

    expect([$hit?->source, $hit?->records, $hit?->exists, $hit?->ttl])->toBe([Source::Cache, [], $exists, 1])
        ->and($cache->get('missing.example', 28))->toBeNull();
})->with(['no such name' => false, 'nothing of that type' => true]);

it('serves a remembered failure, the same exception, until its seconds have passed', function (Throwable $failure, int $ttl): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $cache = new Cache(Clients::config(), $clock);
    $cache->put(new Outcome('example.com', 1, Source::Server, '192.0.2.53:53', 5.0, failure: $failure, ttl: $ttl));
    $clock->advance($ttl - 1);
    $hit = $cache->get('example.com', 1);
    $clock->advance(1);

    expect([$hit?->source, $hit?->failure, $hit?->records, $hit?->exists])->toBe([Source::Cache, $failure, [], null])
        ->and($cache->get('example.com', 1))->toBeNull();
})->with([
    'LookupFailed for 5 s' => [new LookupFailed('example.com', 1, []), 5],
    'LookupTimedOut for 1 s' => [new LookupTimedOut('example.com', 1, 5.0, []), 1],
]);

it('never serves an outcome with a TTL of 0', function (): void {
    $cache = new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'));
    $cache->put(cacheAnswer(ttl: 0));

    expect($cache->get('example.com', 1))->toBeNull();
});

it('keeps a question of another type apart', function (): void {
    $cache = new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'));
    $cache->put(cacheAnswer());

    expect($cache->get('example.com', 28))->toBeNull();
});

it('drops the least recently used answer first', function (): void {
    $cache = new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'), size: 3);

    foreach (['a', 'b', 'c'] as $name) {
        $cache->put(cacheAnswer("{$name}.example"));
    }

    $cache->get('a.example', 1);
    $cache->put(cacheAnswer('d.example'));

    expect(array_map(static fn(string $name): bool => $cache->get("{$name}.example", 1) instanceof Outcome, ['a', 'b', 'c', 'd']))->toBe([true, false, true, true]);
});

it('keeps 4,096 answers by default and drops the first on the 4,097th write', function (): void {
    $cache = new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'));

    foreach (range(1, 4_097) as $number) {
        $cache->put(cacheAnswer("n{$number}.example"));
    }

    expect([$cache->get('n1.example', 1), $cache->get('n2.example', 1)?->source, $cache->get('n4097.example', 1)?->source])->toBe([null, Source::Cache, Source::Cache]);
});

it('writes an answer to the shared cache under dns. and 40 hex characters of SHA-256 over the servers in force and its question, with the digest of those servers, its question, its lifetime as the TTL, the second it was written and an absolute expiry', function (): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $store = new Store();
    new Cache(Clients::config(), $clock, $store)->put(cacheAnswer('Example.COM'));

    expect($store->writes)->toHaveCount(1)
        ->and($store->writes[0][0])->toMatch('/^dns\.[0-9a-f]{40}$/')
        ->and($store->writes[0][0])->toBe(cacheKey())
        ->and($store->writes[0][2])->toBe(60)
        ->and($store->writes[0][1])->toBe(['v' => 1, 'servers' => cacheScope(), 'name' => 'example.com', 'type' => 1, 'at' => $clock->now()->getTimestamp(), 'expires' => $clock->now()->getTimestamp() + 60, 'exists' => true, 'records' => [
            ['Example.COM', 1, 300, base64_encode("\xc0\x00\x02\x01")],
            ['Example.COM', 1, 60, base64_encode("\xc0\x00\x02\x02")],
        ]]);
});

it('reads an answer another cache shared when memory has nothing, each record less the seconds since it was written, and copies it into memory', function (): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $store = new Store();
    new Cache(Clients::config(), $clock, $store)->put(cacheAnswer());
    $clock->advance(10);
    $other = new Cache(Clients::config(), $clock, $store);
    $hit = $other->get('example.com', 1);
    $again = $other->get('EXAMPLE.com', 1);

    expect([$hit?->name, $hit?->source, $hit?->server, $hit?->exists, $hit?->ttl, $hit === null ? null : cacheTtls($hit)])->toBe(['example.com', Source::Cache, null, true, 50, [290, 50]])
        ->and([$again?->source, $again === null ? null : cacheTtls($again)])->toBe([Source::Cache, [290, 50]])
        ->and($store->reads)->toBe([cacheKey()]);
});

it('shares a negative answer with its exists', function (): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $store = new Store();
    new Cache(Clients::config(), $clock, $store)->put(new Outcome('missing.example', 1, Source::Server, '192.0.2.53:53', 0.001, [], false, ttl: 300));
    $hit = new Cache(Clients::config(), $clock, $store)->get('missing.example', 1);

    expect([$hit?->source, $hit?->records, $hit?->exists, $hit?->ttl])->toBe([Source::Cache, [], false, 300]);
});

it('shares no failure', function (Throwable $failure): void {
    $store = new Store();
    new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'), $store)->put(new Outcome('example.com', 1, Source::Server, '192.0.2.53:53', 5.0, failure: $failure, ttl: 5));

    expect($store->writes)->toBe([]);
})->with([
    'LookupFailed' => [new LookupFailed('example.com', 1, [])],
    'LookupTimedOut' => [new LookupTimedOut('example.com', 1, 5.0, [])],
]);

it('takes a shared value only of its own shape and version, within a day of its expiry and with records that read', function (Closure $value, bool $hit): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $now = $clock->now()->getTimestamp();
    $store = new Store();
    $store->values[cacheKey()] = $value($now);

    expect(new Cache(Clients::config(), $clock, $store)->get('example.com', 1) instanceof Outcome)->toBe($hit);
})->with([
    'a well-formed value' => [static fn(int $now): array => cacheValue($now + 60), true],
    'a value 86,400 s from its expiry' => [static fn(int $now): array => cacheValue($now + 86_400), true],
    'not an array' => [static fn(int $now): string => 'example.com', false],
    'version 2' => [static fn(int $now): array => ['v' => 2] + cacheValue($now + 60), false],
    'another set of servers' => [static fn(int $now): array => ['servers' => cacheScope('192.0.2.99 53')] + cacheValue($now + 60), false],
    'no servers' => [static fn(int $now): array => array_diff_key(cacheValue($now + 60), ['servers' => true]), false],
    'no version' => [static fn(int $now): array => array_diff_key(cacheValue($now + 60), ['v' => true]), false],
    'no name' => [static fn(int $now): array => array_diff_key(cacheValue($now + 60), ['name' => true]), false],
    'no type' => [static fn(int $now): array => array_diff_key(cacheValue($now + 60), ['type' => true]), false],
    'no second it was written' => [static fn(int $now): array => array_diff_key(cacheValue($now + 60), ['at' => true]), false],
    'a second it was written that is no integer' => [static fn(int $now): array => ['at' => (string) $now] + cacheValue($now + 60), false],
    'a record whose TTL ran out before the expiry' => [static fn(int $now): array => cacheValue($now + 60, at: $now - 300), false],
    'no exists' => [static fn(int $now): array => array_diff_key(cacheValue($now + 60), ['exists' => true]), false],
    'an exists that is no boolean' => [static fn(int $now): array => ['exists' => 'yes'] + cacheValue($now + 60), false],
    'an expiry that is no integer' => [static fn(int $now): array => ['expires' => (string) ($now + 60)] + cacheValue($now + 60), false],
    'an expiry that has come' => [static fn(int $now): array => cacheValue($now), false],
    'an expiry more than 86,400 s ahead' => [static fn(int $now): array => cacheValue($now + 86_401), false],
    'records that are no list' => [static fn(int $now): array => ['records' => ['a' => ['example.com', 1, 300, base64_encode("\xc0\x00\x02\x01")]]] + cacheValue($now + 60), false],
    'records that are no array' => [static fn(int $now): array => ['records' => 'example.com'] + cacheValue($now + 60), false],
    'a record of three fields' => [static fn(int $now): array => ['records' => [['example.com', 1, 300]]] + cacheValue($now + 60), false],
    'a record that is no list' => [static fn(int $now): array => ['records' => [['name' => 'example.com', 'type' => 1, 'ttl' => 300, 'data' => base64_encode("\xc0\x00\x02\x01")]]] + cacheValue($now + 60), false],
    'a record with a type that is no integer' => [static fn(int $now): array => ['records' => [['example.com', '1', 300, base64_encode("\xc0\x00\x02\x01")]]] + cacheValue($now + 60), false],
    'a record with a negative TTL' => [static fn(int $now): array => ['records' => [['example.com', 1, -1, base64_encode("\xc0\x00\x02\x01")]]] + cacheValue($now + 60), false],
    'a record with a type past 65,535' => [static fn(int $now): array => ['records' => [['example.com', 65_536, 300, base64_encode("\xc0\x00\x02\x01")]]] + cacheValue($now + 60), false],
    'a record whose data is not base64' => [static fn(int $now): array => ['records' => [['example.com', 1, 300, '*not base64*']]] + cacheValue($now + 60), false],
    'a record whose data Records refuses' => [static fn(int $now): array => ['records' => [['example.com', 1, 300, base64_encode("\xc0\x00\x02")]]] + cacheValue($now + 60), false],
    'a second it was written of PHP_INT_MIN' => [static fn(int $now): array => cacheValue($now + 60, at: PHP_INT_MIN), false],
    'a second it was written of PHP_INT_MAX' => [static fn(int $now): array => cacheValue($now + 60, at: PHP_INT_MAX), false],
    'a second it was written more than 86,400 s ahead' => [static fn(int $now): array => cacheValue($now + 60, at: $now + 86_401), false],
    'a second it was written more than 86,400 s before its expiry' => [static fn(int $now): array => cacheValue($now + 60, at: $now + 60 - 86_401, ttls: [100_000]), false],
    'an expiry of PHP_INT_MIN, written by a clock ahead' => [static fn(int $now): array => cacheValue(PHP_INT_MIN, at: $now + 100), false],
    'an expiry of PHP_INT_MAX' => [static fn(int $now): array => cacheValue(PHP_INT_MAX, at: $now), false],
    'a record with a TTL of PHP_INT_MIN' => [static fn(int $now): array => cacheValue($now + 60, ttls: [PHP_INT_MIN]), false],
]);

it('takes a shared cache that throws on reading as a miss', function (): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $store = new Store();
    $store->values[cacheKey()] = cacheValue($clock->now()->getTimestamp() + 60);
    $store->down = 'get';

    expect(new Cache(Clients::config(), $clock, $store)->get('example.com', 1))->toBeNull()
        ->and($store->reads)->toBe([cacheKey()]);
});

it('keeps an answer in memory when the shared cache throws on writing', function (): void {
    $store = new Store();
    $store->down = 'set';
    $cache = new Cache(Clients::config(), new FakeClock('2027-01-01 00:00:00'), $store);
    $cache->put(cacheAnswer());

    expect($cache->get('example.com', 1)?->source)->toBe(Source::Cache)
        ->and($store->writes)->toBe([]);
});

it('takes a shared value that names another question as a miss and copies nothing into memory', function (string $name, int $type): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $store = new Store();
    $store->values[cacheKey()] = cacheValue($clock->now()->getTimestamp() + 60, $name, $type);
    $cache = new Cache(Clients::config(), $clock, $store);

    expect([$cache->get('example.com', 1), $cache->get('example.com', 1)])->toBe([null, null])
        ->and($store->reads)->toBe([cacheKey(), cacheKey()]);
})->with([
    'another name' => ['other.example', 1],
    'the name in other letters' => ['Example.com', 1],
    'another type' => ['example.com', 28],
]);

it('counts no seconds gone for a value written by a clock ahead of its own, and gives no record more than the expiry leaves', function (): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $now = $clock->now()->getTimestamp();
    $store = new Store();
    $store->values[cacheKey()] = cacheValue($now + 60, at: $now + 100, ttls: [300, 30]);
    $hit = new Cache(Clients::config(), $clock, $store)->get('example.com', 1);

    expect([$hit?->ttl, $hit === null ? null : cacheTtls($hit)])->toBe([60, [60, 30]]);
});

it('keeps the shared answers of other servers apart and shares those of the same servers in another order', function (array $servers, bool $hit): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $store = new Store();
    new Cache(Clients::config(['192.0.2.53', '[2001:db8::53]:5353']), $clock, $store)->put(cacheAnswer());
    $seen = new Cache(Clients::config($servers), $clock, $store)->get('example.com', 1);

    expect($seen instanceof Outcome)->toBe($hit)
        ->and($store->writes[0][1]['servers'] ?? null)->toBe(cacheScope('192.0.2.53 53', '2001:db8::53 5353'));
})->with([
    'the same servers in another order' => [['[2001:db8::53]:5353', '192.0.2.53'], true],
    'another server' => [['192.0.2.99'], false],
    'one of the two' => [['192.0.2.53'], false],
    'the same address on another port' => [['192.0.2.53', '[2001:db8::53]:53'], false],
]);

it('empties memory and misses the shared answer made under the old servers when the servers in force change, and keeps memory when only another setting does', function (): void {
    $clock = new FakeClock('2027-01-01 00:00:00');
    $store = new Store();
    $machine = new class {
        public Config $config;
    };
    $machine->config = Config::of(['192.0.2.53'], [], 1, 5, 1, false);
    $cache = new Cache(static fn(): Config => $machine->config, $clock, $store);
    $alone = new Cache(static fn(): Config => $machine->config, $clock);
    $cache->put(cacheAnswer());
    $alone->put(cacheAnswer());
    $machine->config = Config::of(['192.0.2.53'], ['corp.example'], 2, 3, 2, true);
    $kept = [$cache->get('example.com', 1)?->source, $alone->get('example.com', 1)?->source, $store->reads];
    $machine->config = Config::of(['192.0.2.99'], [], 1, 5, 1, false);
    $moved = [$cache->get('example.com', 1), $alone->get('example.com', 1)];
    $machine->config = Config::of(['192.0.2.53'], [], 1, 5, 1, false);
    $back = [$cache->get('example.com', 1)?->source, $alone->get('example.com', 1)];

    expect($kept)->toBe([Source::Cache, Source::Cache, []])
        ->and($moved)->toBe([null, null])
        ->and($back)->toBe([Source::Cache, null])
        ->and($store->reads)->toHaveCount(2);
});
