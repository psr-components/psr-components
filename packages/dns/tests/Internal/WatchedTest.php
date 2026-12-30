<?php

declare(strict_types=1);

use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Dns\Internal\Watched;
use PsrComponents\Dns\Tests\Support\Machine;

it('looks at a file no more than once in five seconds and reads it again only when it changed', function (): void {
    $path = Machine::make()->resolvConf;
    file_put_contents($path, 'one');
    touch($path, 1_800_000_000);
    $clock = new FakeClock('2027-01-01 00:00:00');
    $parsed = 0;
    $watched = new Watched($path, $clock, static function (string $text) use (&$parsed): string {
        ++$parsed;

        return $text;
    });
    $seen = [$watched->get()];

    file_put_contents($path, 'two');
    touch($path, 1_800_000_010);
    $seen[] = $watched->get();
    $clock->advance(4);
    $seen[] = $watched->get();
    $clock->advance(1);
    $seen[] = $watched->get();
    $clock->advance(5);
    $seen[] = $watched->get();
    unlink($path);
    $clock->advance(5);
    $seen[] = $watched->get();

    expect($seen)->toBe(['one', 'one', 'one', 'two', 'two', ''])->and($parsed)->toBe(3);
});

it('reads again when only the size changed and when the file appears', function (): void {
    $path = Machine::make()->resolvConf;
    $clock = new FakeClock('2027-01-01 00:00:00');
    $watched = new Watched($path, $clock, static fn(string $text): string => $text);
    $seen = [$watched->get()];

    file_put_contents($path, 'ab');
    touch($path, 1_800_000_000);
    $clock->advance(5);
    $seen[] = $watched->get();

    file_put_contents($path, 'abc');
    touch($path, 1_800_000_000);
    $clock->advance(5);
    $seen[] = $watched->get();

    expect($seen)->toBe(['', 'ab', 'abc']);
});

it('looks at the file again when the clock is behind its last look, as when the wall clock is stepped back', function (): void {
    $path = Machine::make()->resolvConf;
    file_put_contents($path, 'one');
    touch($path, 1_800_000_000);
    $clock = new FakeClock('2027-01-01 00:00:00');
    $watched = new Watched($path, $clock, static fn(string $text): string => $text);
    $seen = [$watched->get()];

    file_put_contents($path, 'two');
    touch($path, 1_800_000_010);
    $clock->set('2026-12-31 23:00:00');
    $seen[] = $watched->get();
    file_put_contents($path, 'three');
    touch($path, 1_800_000_020);
    $clock->advance(4);
    $seen[] = $watched->get();

    expect($seen)->toBe(['one', 'two', 'two']);
});
