<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\Quote;

it('escapes every byte outside printable ASCII, and the backslash, as \\xNN', function (): void {
    expect(Quote::bytes("a b~\n\x1b[31m\\\x7f\x80\xff\x00"))->toBe('a b~\\x0a\\x1b[31m\\x5c\\x7f\\x80\\xff\\x00');
});

it('shows at most eight names, each cut at 32 bytes with a mark', function (): void {
    $names = ['h2', str_repeat('z', 32), str_repeat('y', 33), "a\nb", '3', '4', '5', '6', '7', '8'];

    expect(Quote::names($names))->toBe('h2, ' . str_repeat('z', 32) . ', ' . str_repeat('y', 32) . '…, a\\x0ab, 3, 4, 5, 6 and 2 more')
        ->and(Quote::names(['h2', 'http/1.1']))->toBe('h2, http/1.1');
});

it('shows at most 512 bytes of a text, cut before it is escaped and marked where it was cut', function (): void {
    expect(Quote::text(str_repeat('a', 512)))->toBe(str_repeat('a', 512))
        ->and(Quote::text(str_repeat("\n", 513)))->toBe(str_repeat('\\x0a', 512) . '…')
        ->and(Quote::text(''))->toBe('');
});

it('cuts a name before it escapes it, so that a cut never splits an escape', function (): void {
    expect(Quote::names([str_repeat("\n", 40)]))->toBe(str_repeat('\\x0a', 32) . '…');
});
