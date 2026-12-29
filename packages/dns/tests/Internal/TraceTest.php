<?php

declare(strict_types=1);

use PsrComponents\Dns\Internal\Trace;

it('lists what each server did in the order it was added', function (): void {
    $trace = new Trace();
    $empty = $trace->tries();
    $trace->add('192.0.2.53:53', Trace::SILENT);
    $trace->add('[2001:db8::53]:53', Trace::FAILURE);
    $trace->add('192.0.2.53:53', 'response code 9');

    expect($empty)->toBe([])->and($trace->tries())->toBe([
        ['server' => '192.0.2.53:53', 'outcome' => 'no reply'],
        ['server' => '[2001:db8::53]:53', 'outcome' => 'server failure'],
        ['server' => '192.0.2.53:53', 'outcome' => 'response code 9'],
    ]);
});

it('names every outcome a try can have', function (): void {
    expect([Trace::SILENT, Trace::FAILURE, Trace::REFUSED, Trace::FORMAT, Trace::MALFORMED, Trace::LOST, Trace::UNREACHABLE, Trace::CUT])
        ->toBe(['no reply', 'server failure', 'refused', 'format error', 'malformed reply', 'connection lost', 'cannot be reached', 'cut off']);
});

it('lists the tries of a linked trace after its own, also those added after the link', function (): void {
    $own = new Trace();
    $shared = new Trace();
    $other = new Trace();
    $shared->add('192.0.2.1:53', Trace::REFUSED);
    $own->link($shared);
    $own->link($other);
    $own->add('192.0.2.2:53', Trace::SILENT);
    $shared->add('192.0.2.3:53', Trace::LOST);
    $other->add('192.0.2.4:53', Trace::CUT);

    expect(array_column($own->tries(), 'server'))->toBe(['192.0.2.2:53', '192.0.2.1:53', '192.0.2.3:53', '192.0.2.4:53'])
        ->and(array_column($shared->tries(), 'server'))->toBe(['192.0.2.1:53', '192.0.2.3:53']);
});
