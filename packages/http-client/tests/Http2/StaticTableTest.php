<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http2\Hpack\StaticTable;

it('finds entries in the static table', function (): void {
    expect(StaticTable::ENTRIES)->toHaveCount(61)
        ->and(StaticTable::ENTRIES[0])->toBe([':authority', ''])
        ->and(StaticTable::ENTRIES[60])->toBe(['www-authenticate', ''])
        ->and(StaticTable::find(':method', 'GET'))->toBe([2, true])
        ->and(StaticTable::find(':method', 'PUT'))->toBe([2, false])
        ->and(StaticTable::find(':status', '404'))->toBe([13, true])
        ->and(StaticTable::find('x-custom', ''))->toBe([0, false]);
});
