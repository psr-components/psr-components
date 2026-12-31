<?php

declare(strict_types=1);

use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Http\Client\Internal\AltSvc\Registry;
use PsrComponents\Http\Client\Tests\Support\InvalidCacheKey;
use PsrComponents\Http\Client\Tests\Support\RecordingCache;
use PsrComponents\Http\Client\Tests\Support\ThrowingCache;
use PsrComponents\SimpleCache\SimpleCache;

it('has the values the specification names', function (): void {
    expect(Registry::BROKEN)->toBe(300)
        ->and(Registry::CAPACITY)->toBe(256)
        ->and(Registry::KEY_PREFIX)->toBe('psr_components.alt_svc.');
});

it('knows nothing about an origin it has not heard from', function (): void {
    expect(new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'))->usable('https://example.com:443'))->toBeFalse();
});

it('keeps h3 until max-age runs out', function (string $field, int $seconds): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $registry = new Registry(null, $clock);
    $registry->learn('https://example.com:443', $field);

    $clock->advance($seconds - 1);
    expect($registry->usable('https://example.com:443'))->toBeTrue();

    $clock->advance(1);
    expect($registry->usable('https://example.com:443'))->toBeFalse();
})->with([
    'ma=60' => ['h3=":443"; ma=60', 60],
    'default' => ['h3=":443"', 86_400],
    'capped' => ['h3=":443"; ma=99999999', 2_592_000],
    'at the cap' => ['h3=":443"; ma=2592000', 2_592_000],
]);

it('counts only h3 on the origin itself', function (string $origin, string $field, bool $usable): void {
    $registry = new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'));
    $registry->learn($origin, $field);

    expect($registry->usable($origin))->toBe($usable);
})->with([
    'own port' => ['https://example.com:443', 'h3=":443"', true],
    'another port' => ['https://example.com:443', 'h3=":8443"', false],
    'another host' => ['https://example.com:443', 'h3="other.example:443"', false],
    'a draft' => ['https://example.com:443', 'h3-29=":443"', false],
    'h2' => ['https://example.com:443', 'h2=":443"', false],
    'plain http' => ['http://example.com:80', 'h3=":80"', false],
    'the same host in capitals' => ['https://example.com:443', 'h3="EXAMPLE.com:443"', true],
    'the same host with an origin in lower case' => ['https://example.com:8443', 'h3="example.com:8443"', true],
    'an IPv6 host' => ['https://[::1]:443', 'h3="[::1]:443"', true],
    'another IPv6 host' => ['https://[::1]:443', 'h3="[::2]:443"', false],
    'an IPv6 origin, no host given' => ['https://[::1]:443', 'h3=":443"', true],
    'an IPvFuture origin, no host given' => ['https://[v1.example]:443', 'h3=":443"', false],
    'a zoned IPv6 origin written with %25, no host given' => ['https://[fe80::1%25en0]:443', 'h3=":443"', true],
    'a name in brackets as the origin' => ['https://[example.com]:443', 'h3="example.com:443"', false],
    'an origin with an opening bracket alone' => ['https://[::1:443', 'h3=":443"', false],
    'a second alternative is the one that counts' => ['https://example.com:443', 'h3=":8443", h3=":443"', true],
    'a zero max-age on the only alternative' => ['https://example.com:443', 'h3=":443"; ma=0', false],
    'a zero max-age first, a good one after' => ['https://example.com:443', 'h3=":443"; ma=0, h3=":443"; ma=60', true],
]);

it('replaces what it knew with each valid Alt-Svc', function (): void {
    $registry = new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'));
    $origin = 'https://example.com:443';

    $registry->learn($origin, 'h3=":443"');
    expect($registry->usable($origin))->toBeTrue();
    $registry->learn($origin, 'h2=":443"');
    expect($registry->usable($origin))->toBeFalse();

    $registry->learn($origin, 'h3=":443"');
    $registry->learn($origin, 'clear');
    expect($registry->usable($origin))->toBeFalse();

    $registry->learn($origin, 'h3=":443"');
    $registry->learn($origin, 'h3=":443"; ma=0');
    expect($registry->usable($origin))->toBeFalse();
});

it('ignores a malformed value', function (): void {
    $registry = new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'));
    $origin = 'https://example.com:443';
    $registry->learn($origin, 'h3=":443"');
    $registry->learn($origin, 'h3=nonsense');

    expect($registry->usable($origin))->toBeTrue();
});

it('keeps origins apart', function (): void {
    $registry = new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'));
    $registry->learn('https://a.example:443', 'h3=":443"');

    expect($registry->usable('https://a.example:443'))->toBeTrue()
        ->and($registry->usable('https://b.example:443'))->toBeFalse();
});

it('marks an origin broken for 300 seconds', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $registry = new Registry(null, $clock);
    $origin = 'https://example.com:443';
    $registry->learn($origin, 'h3=":443"');
    $registry->broken($origin);

    $clock->advance(299);
    expect($registry->usable($origin))->toBeFalse();

    $clock->advance(1);
    expect($registry->usable($origin))->toBeTrue();
});

it('keeps a broken marking through a new Alt-Svc', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $registry = new Registry(null, $clock);
    $origin = 'https://example.com:443';
    $registry->learn($origin, 'h3=":443"');
    $registry->broken($origin);
    $clock->advance(100);
    $registry->learn($origin, 'h3=":443"');

    expect($registry->usable($origin))->toBeFalse();

    $clock->advance(199);
    expect($registry->usable($origin))->toBeFalse();

    $clock->advance(1);
    expect($registry->usable($origin))->toBeTrue();
});

it('marks an origin broken that advertised nothing', function (): void {
    $registry = new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'));
    $registry->broken('https://example.com:443');
    $registry->learn('https://example.com:443', 'h3=":443"');

    expect($registry->usable('https://example.com:443'))->toBeFalse();
});

it('holds 256 origins and evicts the oldest written', function (): void {
    $registry = new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'));

    for ($i = 0; $i < 256; ++$i) {
        $registry->learn("https://h{$i}.example:443", 'h3=":443"');
    }

    expect($registry->usable('https://h0.example:443'))->toBeTrue();

    $registry->learn('https://h256.example:443', 'h3=":443"');

    expect($registry->usable('https://h0.example:443'))->toBeFalse()
        ->and($registry->usable('https://h1.example:443'))->toBeTrue()
        ->and($registry->usable('https://h256.example:443'))->toBeTrue();
});

it('moves a re-learned origin to the newest position', function (): void {
    $registry = new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'));

    for ($i = 0; $i < 256; ++$i) {
        $registry->learn("https://h{$i}.example:443", 'h3=":443"');
    }

    $registry->learn('https://h0.example:443', 'h3=":443"');
    $registry->learn('https://h256.example:443', 'h3=":443"');

    expect($registry->usable('https://h0.example:443'))->toBeTrue()
        ->and($registry->usable('https://h1.example:443'))->toBeFalse()
        ->and($registry->usable('https://h2.example:443'))->toBeTrue();
});

it('counts a broken marking as a write for eviction', function (): void {
    $registry = new Registry(null, new FakeClock('2026-01-01 00:00:00 UTC'));

    for ($i = 0; $i < 256; ++$i) {
        $registry->learn("https://h{$i}.example:443", 'h3=":443"');
    }

    $registry->broken('https://h0.example:443');
    $registry->learn('https://h256.example:443', 'h3=":443"');

    expect($registry->usable('https://h1.example:443'))->toBeFalse()
        ->and($registry->usable('https://h2.example:443'))->toBeTrue();
});

it('shares what it learns through a cache', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new SimpleCache();
    $first = new Registry($cache, $clock);
    $second = new Registry($cache, $clock);
    $origin = 'https://example.com:443';

    $first->learn($origin, 'h3=":443"; ma=1000');
    expect($second->usable($origin))->toBeTrue();

    $second->broken($origin);
    expect($first->usable($origin))->toBeFalse();

    $clock->advance(300);
    expect($first->usable($origin))->toBeTrue()
        ->and($second->usable($origin))->toBeTrue();

    $clock->advance(700);
    expect($first->usable($origin))->toBeFalse()
        ->and($second->usable($origin))->toBeFalse();
});

it('forgets in memory what the cache no longer holds', function (): void {
    $cache = new RecordingCache();
    $registry = new Registry($cache, new FakeClock('2026-01-01 00:00:00 UTC'));
    $registry->learn('https://example.com:443', 'h3=":443"');
    $cache->values = [];

    expect($registry->usable('https://example.com:443'))->toBeFalse();
});

it('stores a fixed key, value and time to live', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $now = $clock->now()->getTimestamp();

    $registry->learn($origin, 'h3=":443"; ma=60');

    $key = 'psr_components.alt_svc.' . sha1($origin);
    expect($cache->values)->toBe([$key => ['h3' => $now + 60, 'broken' => 0]])
        ->and($cache->ttls[$key])->toBe(60)
        ->and(strlen($key))->toBe(63)
        ->and($key)->toMatch('/^[A-Za-z0-9_.]{63}$/');

    $registry->broken($origin);
    expect($cache->values[$key])->toBe(['h3' => $now + 60, 'broken' => $now + 300])
        ->and($cache->ttls[$key])->toBe(300);
});

it('deletes an entry whose times have both passed', function (): void {
    $cache = new RecordingCache();
    $registry = new Registry($cache, new FakeClock('2026-01-01 00:00:00 UTC'));
    $origin = 'https://example.com:443';
    $key = 'psr_components.alt_svc.' . sha1($origin);

    $registry->learn($origin, 'h3=":443"');
    $registry->learn($origin, 'clear');

    expect($cache->values)->toBe([])
        ->and($cache->deleted)->toBe([$key]);
});

it('carries on from memory when the cache throws', function (Throwable $error): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $registry = new Registry(new ThrowingCache($error), $clock);
    $origin = 'https://example.com:443';

    $registry->learn($origin, 'h3=":443"');
    expect($registry->usable($origin))->toBeTrue();

    $registry->broken($origin);
    expect($registry->usable($origin))->toBeFalse();

    $registry->learn($origin, 'clear');
    $clock->advance(300);
    expect($registry->usable($origin))->toBeFalse();
})->with([
    'a runtime exception' => [new RuntimeException('down')],
    'an invalid argument' => [new InvalidCacheKey('key')],
]);

it('does not catch an error from the cache', function (): void {
    $registry = new Registry(new ThrowingCache(new TypeError('bug')), new FakeClock('2026-01-01 00:00:00 UTC'));

    expect(static fn() => $registry->usable('https://example.com:443'))->toThrow(TypeError::class);
});

it('counts any other value in the cache as absent', function (mixed $value): void {
    $cache = new RecordingCache();
    $registry = new Registry($cache, new FakeClock('2026-01-01 00:00:00 UTC'));
    $origin = 'https://example.com:443';
    $cache->values['psr_components.alt_svc.' . sha1($origin)] = $value;

    expect($registry->usable($origin))->toBeFalse();

    $registry->learn($origin, 'h3=":443"');

    expect($registry->usable($origin))->toBeTrue();
})->with([
    'a string' => ['x'],
    'a string h3' => [['h3' => '1']],
    'no broken' => [['h3' => 1]],
    'a string broken' => [['h3' => PHP_INT_MAX, 'broken' => '0']],
    'an object' => [new stdClass()],
    'null' => [null],
]);

it('cuts a cached broken marking back to 300 seconds from now', function (int $ahead): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $key = Registry::KEY_PREFIX . sha1($origin);
    $now = $clock->now()->getTimestamp();
    $cache->values[$key] = ['h3' => $now + 1000, 'broken' => $ahead === PHP_INT_MAX ? PHP_INT_MAX : $now + $ahead];

    expect($registry->usable($origin))->toBeFalse();

    $registry->learn($origin, 'h3=":443"');

    expect($cache->values[$key] ?? null)->toBe(['h3' => $now + 86_400, 'broken' => $now + 300]);

    $clock->advance(299);
    expect($registry->usable($origin))->toBeFalse();

    $clock->advance(1);
    expect($registry->usable($origin))->toBeTrue();
})->with(['one second past a marking' => [301], 'the largest integer' => [PHP_INT_MAX]]);

it('cuts a cached h3 back to the longest max-age from now', function (int $ahead): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $key = Registry::KEY_PREFIX . sha1($origin);
    $now = $clock->now()->getTimestamp();
    $cache->values[$key] = ['h3' => $ahead === PHP_INT_MAX ? PHP_INT_MAX : $now + $ahead, 'broken' => 0];

    expect($registry->usable($origin))->toBeTrue();

    $registry->broken($origin);

    expect($cache->values[$key] ?? null)->toBe(['h3' => $now + 2_592_000, 'broken' => $now + 300])
        ->and($cache->ttls[$key] ?? null)->toBe(2_592_000);
})->with(['one second past the longest max-age' => [2_592_001], 'the largest integer' => [PHP_INT_MAX]]);

it('keeps a broken marking written by a registry whose clock runs a second ahead', function (): void {
    $cache = new RecordingCache();
    $origin = 'https://example.com:443';
    $writer = new Registry($cache, new FakeClock('2026-01-01 00:00:01 UTC'));
    $reader = new Registry($cache, new FakeClock('2026-01-01 00:00:00 UTC'));
    $writer->learn($origin, 'h3=":443"');
    $writer->broken($origin);

    expect($reader->usable($origin))->toBeFalse();

    $reader->learn($origin, 'h3=":443"; ma=60');

    expect(new Registry($cache, new FakeClock('2026-01-01 00:00:01 UTC'))->usable($origin))->toBeFalse()
        ->and($writer->usable($origin))->toBeFalse();
});

it('reads a valid foreign-written entry', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $cache->values['psr_components.alt_svc.' . sha1($origin)] = ['h3' => $clock->now()->getTimestamp() + 10, 'broken' => 0];

    expect($registry->usable($origin))->toBeTrue();
});

it('never holds more than 256 origins loaded from a cache', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $until = $clock->now()->getTimestamp() + 1000;

    for ($i = 0; $i < 300; ++$i) {
        $cache->values[Registry::KEY_PREFIX . sha1("https://h{$i}.example:443")] = ['h3' => $until, 'broken' => 0];
    }

    for ($i = 0; $i < 300; ++$i) {
        expect($registry->usable("https://h{$i}.example:443"))->toBeTrue();
    }

    $cache->getError = new RuntimeException('down');

    $usable = 0;

    for ($i = 0; $i < 300; ++$i) {
        $usable += (int) $registry->usable("https://h{$i}.example:443");
    }

    expect($usable)->toBe(256)
        ->and($registry->usable('https://h43.example:443'))->toBeFalse()
        ->and($registry->usable('https://h44.example:443'))->toBeTrue();
});

it('keeps a broken marking when the cache cannot be written', function (string $mode): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $registry->learn($origin, 'h3=":443"');

    if ($mode === 'throws') {
        $cache->setError = new RuntimeException('read-only');
    } else {
        $cache->refuseSet = true;
    }

    $registry->broken($origin);

    $clock->advance(299);
    expect($registry->usable($origin))->toBeFalse();

    $clock->advance(1);
    expect($registry->usable($origin))->toBeTrue();
})->with(['set throws' => ['throws'], 'set returns false' => ['false']]);

it('applies a clear that another registry learned through the cache', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new SimpleCache();
    $first = new Registry($cache, $clock);
    $second = new Registry($cache, $clock);
    $origin = 'https://example.com:443';

    $first->learn($origin, 'h3=":443"');
    expect($first->usable($origin))->toBeTrue();

    $second->learn($origin, 'clear');
    expect($first->usable($origin))->toBeFalse();
});

it('takes the later broken marking of the cache and memory', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $now = $clock->now()->getTimestamp();
    $registry->learn($origin, 'h3=":443"');
    $cache->values[Registry::KEY_PREFIX . sha1($origin)] = ['h3' => $now + 1000, 'broken' => $now + 500];

    $clock->advance(400);
    expect($registry->usable($origin))->toBeFalse();

    $clock->advance(100);
    expect($registry->usable($origin))->toBeTrue();
});

it('writes the cache once for a repeated Alt-Svc and reads nothing from it to learn', function (): void {
    $cache = new RecordingCache();
    $registry = new Registry($cache, new FakeClock('2026-01-01 00:00:00 UTC'));
    $origin = 'https://example.com:443';
    $registry->learn($origin, 'h3=":443"');
    $cache->getError = new Error('learn read the cache');
    $cache->setError = new Error('learn wrote the cache');

    for ($i = 1; $i < 100; ++$i) {
        $registry->learn($origin, 'h3=":443"');
    }

    $cache->getError = null;

    expect($registry->usable($origin))->toBeTrue()
        ->and($cache->ttls)->toBe([Registry::KEY_PREFIX . sha1($origin) => 86_400]);
});

it('writes the cache again once less than half the advertised max-age is left', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $key = Registry::KEY_PREFIX . sha1($origin);
    $start = $clock->now()->getTimestamp();
    $registry->learn($origin, 'h3=":443"; ma=1000');

    $clock->advance(500);
    $registry->learn($origin, 'h3=":443"; ma=1000');
    $atHalf = $cache->values[$key];

    $clock->advance(1);
    $registry->learn($origin, 'h3=":443"; ma=1000');

    expect($atHalf)->toBe(['h3' => $start + 1000, 'broken' => 0])
        ->and($cache->values[$key])->toBe(['h3' => $start + 1501, 'broken' => 0])
        ->and($cache->ttls[$key])->toBe(1000);
});

it('replaces a known h3 with a shorter advertised lifetime', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $registry = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $key = Registry::KEY_PREFIX . sha1($origin);
    $now = $clock->now()->getTimestamp();
    $registry->learn($origin, 'h3=":443"; ma=86400');
    $registry->learn($origin, 'h3=":443"; ma=60');

    expect($cache->values[$key] ?? null)->toBe(['h3' => $now + 60, 'broken' => 0])
        ->and($cache->ttls[$key] ?? null)->toBe(60);

    $clock->advance(59);
    expect($registry->usable($origin))->toBeTrue();

    $clock->advance(2);
    expect($registry->usable($origin))->toBeFalse();
});

it('writes the cache when an Alt-Svc withdraws h3 it had learned', function (string $field): void {
    $cache = new RecordingCache();
    $registry = new Registry($cache, new FakeClock('2026-01-01 00:00:00 UTC'));
    $origin = 'https://example.com:443';
    $registry->learn($origin, 'h3=":443"');
    $registry->learn($origin, $field);

    expect($cache->values)->toBe([])
        ->and($cache->deleted)->toBe([Registry::KEY_PREFIX . sha1($origin)])
        ->and($registry->usable($origin))->toBeFalse();
})->with(['clear' => ['clear'], 'ma=0' => ['h3=":443"; ma=0'], 'another port' => ['h3=":8443"']]);

it('sees through the cache a clear that another registry wrote', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $first = new Registry($cache, $clock);
    $second = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $first->learn($origin, 'h3=":443"');

    expect($second->usable($origin))->toBeTrue();

    $second->learn($origin, 'clear');

    expect($first->usable($origin))->toBeFalse()
        ->and($cache->deleted)->toBe([Registry::KEY_PREFIX . sha1($origin)]);
});

it('keeps a broken marking another registry wrote when it writes a newly learned h3', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $first = new Registry($cache, $clock);
    $second = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $second->broken($origin);
    $first->learn($origin, 'h3=":443"');

    expect($first->usable($origin))->toBeFalse()
        ->and($cache->values[Registry::KEY_PREFIX . sha1($origin)]['broken'] ?? 0)->toBe($clock->now()->getTimestamp() + 300);
});

it('writes the cache once for repeated Alt-Svc that withdraws h3 from a registry that knew nothing of the origin', function (string $field): void {
    $cache = new RecordingCache();
    $registry = new Registry($cache, new FakeClock('2026-01-01 00:00:00 UTC'));
    $origin = 'https://example.com:443';
    $registry->learn($origin, $field);
    $cache->getError = new Error('learn read the cache');
    $cache->setError = new Error('learn wrote the cache');

    for ($i = 1; $i < 100; ++$i) {
        $registry->learn($origin, $field);
    }

    expect($cache->deleted)->toBe([Registry::KEY_PREFIX . sha1($origin)])
        ->and($cache->ttls)->toBe([]);
})->with(['clear' => ['clear'], 'another port' => ['h3=":8443"']]);

it('keeps the broken marking another registry wrote when it writes a clear for an origin it knew nothing of', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00 UTC');
    $cache = new RecordingCache();
    $first = new Registry($cache, $clock);
    $origin = 'https://example.com:443';
    $now = $clock->now()->getTimestamp();
    $first->learn($origin, 'h3=":443"');
    $first->broken($origin);
    new Registry($cache, $clock)->learn($origin, 'clear');

    expect($cache->values[Registry::KEY_PREFIX . sha1($origin)] ?? null)->toBe(['h3' => 0, 'broken' => $now + 300])
        ->and($cache->ttls[Registry::KEY_PREFIX . sha1($origin)] ?? null)->toBe(300);

    $clock->advance(300);

    expect($first->usable($origin))->toBeFalse();
});
