<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Dns\Internal\Order;

/** @param array<string, ?string> $sources */
function orderFrom(array $sources): void
{
    Order::$source = static fn(string $destination): ?string => $sources[$destination];
}

it('orders destinations as RFC 6724 section 10.2 does', function (array $sources, array $ordered): void {
    orderFrom($sources);
    $order = new Order(new FakeClock());

    expect($order->sort(array_keys($sources)))->toBe($ordered)
        ->and(new Order(new FakeClock())->sort(array_reverse(array_keys($sources))))->toBe($ordered);
})->with([
    'matching scope' => [['2001:db8:1::1' => '2001:db8:1::2', '198.51.100.121' => '169.254.13.78'], ['2001:db8:1::1', '198.51.100.121']],
    'matching scope, the other way' => [['2001:db8:1::1' => 'fe80::1', '198.51.100.121' => '198.51.100.117'], ['198.51.100.121', '2001:db8:1::1']],
    'higher precedence' => [['2001:db8:1::1' => '2001:db8:1::2', '10.1.2.3' => '10.1.2.4'], ['2001:db8:1::1', '10.1.2.3']],
    'smaller scope' => [['2001:db8:1::1' => '2001:db8:1::2', 'fe80::1' => 'fe80::2'], ['fe80::1', '2001:db8:1::1']],
    'longest matching prefix' => [['2001:db8:1::1' => '2001:db8:1::2', '2001:db8:3ffe::1' => '2001:db8:3f44::2'], ['2001:db8:1::1', '2001:db8:3ffe::1']],
    'matching label' => [['2002:c633:6401::1' => '2002:c633:6401::2', '2001:db8:1::1' => '2002:c633:6401::2'], ['2002:c633:6401::1', '2001:db8:1::1']],
    'higher precedence over a matching label' => [['2002:c633:6401::1' => '2002:c633:6401::2', '2001:db8:1::1' => '2001:db8:1::2'], ['2001:db8:1::1', '2002:c633:6401::1']],
]);

it('orders destinations by the precedence and scope of the default policy table', function (array $sources, array $ordered): void {
    orderFrom($sources);

    expect(new Order(new FakeClock())->sort(array_keys($sources)))->toBe($ordered)
        ->and(new Order(new FakeClock())->sort(array_reverse(array_keys($sources))))->toBe($ordered);
})->with([
    'loopback over global' => [['2001:db8::1' => '2001:db8::1', '::1' => '::1'], ['::1', '2001:db8::1']],
    'a 6to4 address over a unique local one' => [['fd00::1' => 'fd00::1', '2002:c000:201::1' => '2002:c000:201::1'], ['2002:c000:201::1', 'fd00::1']],
    'Teredo over a unique local address' => [['fd00::1' => 'fd00::1', '2001::1' => '2001::1'], ['2001::1', 'fd00::1']],
    'Teredo over a 6bone address' => [['3ffe::1' => '3ffe::1', '2001::1' => '2001::1'], ['2001::1', '3ffe::1']],
    'a mapped IPv4 address over an IPv4-compatible one' => [['::192.0.2.1' => '::192.0.2.1', '::ffff:192.0.2.1' => '::ffff:192.0.2.1'], ['::ffff:192.0.2.1', '::192.0.2.1']],
    'a site-local address before a global one of the same precedence' => [['3ffe::1' => '3ffe::1', 'fec0::1' => 'fec0::1'], ['fec0::1', '3ffe::1']],
    'IPv4 loopback before a global address' => [['192.0.2.1' => '192.0.2.1', '127.0.0.1' => '127.0.0.1'], ['127.0.0.1', '192.0.2.1']],
    'IPv4 link-local before a global address' => [['192.0.2.1' => '192.0.2.1', '169.254.1.1' => '169.254.1.1'], ['169.254.1.1', '192.0.2.1']],
    'a multicast address by its own scope' => [['ff0e::1' => 'ff0e::1', 'ff05::1' => 'ff05::1', 'ff02::1' => 'ff02::1'], ['ff02::1', 'ff05::1', 'ff0e::1']],
]);

it('leaves destinations the rules cannot tell apart in the order given', function (array $sources): void {
    orderFrom($sources);
    $addresses = array_keys($sources);

    expect(new Order(new FakeClock())->sort($addresses))->toBe($addresses)
        ->and(new Order(new FakeClock())->sort(array_reverse($addresses)))->toBe(array_reverse($addresses));
})->with([
    'two IPv4 addresses, one private' => [['10.0.0.1' => '10.0.0.1', '192.0.2.1' => '192.0.2.1']],
    'IPv4 loopback and link-local' => [['127.0.0.1' => '127.0.0.1', '169.254.1.1' => '169.254.1.1']],
    'two mapped IPv4 addresses' => [['::ffff:192.0.2.1' => '::ffff:192.0.2.1', '::ffff:198.51.100.1' => '::ffff:198.51.100.1']],
    'two IPv4 addresses, one sharing a longer prefix with its source' => [['192.0.2.1' => '192.0.2.2', '198.51.100.1' => '192.0.2.2']],
    'two IPv6 addresses whose prefixes with their source differ only past the first 64 bits' => [['2001:db8:1:1::1' => '2001:db8:1:1::2', '2001:db8:1:1:8000::1' => '2001:db8:1:1::2']],
]);

it('interleaves the families after the sort, each in its sorted order', function (): void {
    orderFrom(['192.0.2.1' => '192.0.2.1', '192.0.2.2' => '192.0.2.2', '2001:db8::1' => '2001:db8::1', '2001:db8::2' => '2001:db8::2', '192.0.2.3' => '192.0.2.3']);
    $order = new Order(new FakeClock());

    expect($order->sort(['192.0.2.1', '192.0.2.2', '2001:db8::1', '2001:db8::2']))->toBe(['2001:db8::1', '192.0.2.1', '2001:db8::2', '192.0.2.2'])
        ->and($order->sort(['192.0.2.1', '192.0.2.2', '192.0.2.3', '2001:db8::1']))->toBe(['2001:db8::1', '192.0.2.1', '192.0.2.2', '192.0.2.3']);
});

it('puts a destination with no source after every other, whatever its family', function (array $sources, array $ordered): void {
    orderFrom($sources);

    expect(new Order(new FakeClock())->sort(array_keys($sources)))->toBe($ordered)
        ->and(new Order(new FakeClock())->sort(array_reverse(array_keys($sources))))->toBe($ordered);
})->with([
    'IPv6 with no source' => [['2001:db8::1' => null, '2001:db8::2' => '2001:db8::2', '192.0.2.1' => '192.0.2.1'], ['2001:db8::2', '192.0.2.1', '2001:db8::1']],
    'IPv4 with no source' => [['192.0.2.1' => null, '192.0.2.2' => '192.0.2.2', '2001:db8::1' => '2001:db8::1'], ['2001:db8::1', '192.0.2.2', '192.0.2.1']],
    'one of each family, IPv6 with no source' => [['2001:db8::1' => null, '192.0.2.1' => '192.0.2.1'], ['192.0.2.1', '2001:db8::1']],
    'a source that is no address' => [['2001:db8::1' => 'nowhere', '192.0.2.1' => '192.0.2.1'], ['192.0.2.1', '2001:db8::1']],
    'neither with a source' => [['2001:db8::1' => null, '192.0.2.1' => null], ['2001:db8::1', '192.0.2.1']],
    'two IPv4 addresses with a source, IPv6 without' => [['192.0.2.1' => '192.0.2.1', '127.0.0.1' => '127.0.0.1', '2001:db8::1' => null], ['127.0.0.1', '192.0.2.1', '2001:db8::1']],
    'two IPv6 addresses with a source, IPv4 without' => [['2001:db8::1' => '2001:db8::1', '::1' => '::1', '192.0.2.1' => null], ['::1', '2001:db8::1', '192.0.2.1']],
    'one without a source in each family, among others with' => [['192.0.2.9' => null, '2001:db8::1' => null, '192.0.2.1' => '192.0.2.1', '127.0.0.1' => '127.0.0.1', '::1' => '::1'], ['::1', '127.0.0.1', '192.0.2.1', '2001:db8::1', '192.0.2.9']],
]);

it('keeps the zone on a link-local address and classifies it as link-local', function (): void {
    orderFrom(['2001:db8::1' => '2001:db8::1', 'fe80::1%en0' => 'fe80::1%en0']);

    expect(new Order(new FakeClock())->sort(['2001:db8::1', 'fe80::1%en0']))->toBe(['fe80::1%en0', '2001:db8::1']);
});

it('sorts a destination that is no address it can read last, as one with no source, and asks no source for it', function (): void {
    $asked = [];
    Order::$source = static function (string $destination) use (&$asked): string {
        $asked[] = $destination;

        return $destination;
    };
    $sorted = new Order(new FakeClock())->sort(['nowhere', '192.0.2.1', '2001:db8::1', '192.0.2.01']);

    expect([$sorted, $asked])->toBe([['2001:db8::1', '192.0.2.1', 'nowhere', '192.0.2.01'], ['192.0.2.1', '2001:db8::1']]);
});

it('remembers the source of each destination for 5 seconds by the resolver\'s clock', function (): void {
    $asked = [];
    Order::$source = static function (string $destination) use (&$asked): string {
        $asked[] = $destination;

        return $destination;
    };
    $clock = new FakeClock();
    $order = new Order($clock);

    $order->sort(['192.0.2.1', '2001:db8::1']);
    $order->sort(['2001:db8::1', '192.0.2.1']);
    $twice = count($asked);
    $clock->advance(4.999);
    $order->sort(['192.0.2.1', '2001:db8::1']);
    $before = count($asked);
    $clock->advance(0.001);
    $order->sort(['192.0.2.1', '2001:db8::1']);
    $after = count($asked);
    $order->sort(['192.0.2.7']);

    expect([$twice, $before, $after, count($asked)])->toBe([2, 2, 4, 4]);
});

it('empties the memory of sources when it would pass 256 destinations', function (): void {
    $asked = 0;
    Order::$source = static function (string $destination) use (&$asked): string {
        ++$asked;

        return $destination;
    };
    $order = new Order(new FakeClock());
    $many = array_map(static fn(int $at): string => '10.0.' . intdiv($at, 256) . '.' . $at % 256, range(0, 255));

    $order->sort($many);
    $order->sort([$many[0], $many[1]]);
    $kept = $asked;
    $order->sort([$many[0], '10.1.0.0']);
    $order->sort([$many[1], $many[2]]);

    expect([$kept, $asked])->toBe([256, 259]);
});

it('finds the source of each destination by connecting a datagram socket to it', function (Closure $run): void {
    $probe = @stream_socket_server('tcp://[::1]:0');

    if ($probe === false) {
        $this->markTestSkipped('cannot listen on ::1');
    }

    fclose($probe);
    Order::$source = null;

    $seen = $run(static fn(): array => [
        new Order(new FakeClock())->sort(['192.0.2.9', '127.0.0.1']),
        new Order(new FakeClock())->sort(['127.0.0.1', '::1']),
    ]);

    expect($seen)->toBe([['127.0.0.1', '192.0.2.9'], ['::1', '127.0.0.1']]);
})->with(Scripted::runners(['192.0.2.9' => Scripted::refuses('No route to host')]));

it('counts a destination async will not connect a socket to as one with no source', function (Closure $script, string $runner): void {
    Order::$source = null;
    $run = Scripted::runners(['192.0.2.9' => $script])[$runner][0];

    expect($run(static fn(): array => new Order(new FakeClock())->sort(['192.0.2.9', '127.0.0.1'])))->toBe(['127.0.0.1', '192.0.2.9']);
})->with([
    'connect failed' => [Scripted::refuses('No route to host')],
    'descriptor limit' => [static fn(): never => throw new DescriptorLimit(1_024)],
    'an address async refuses' => [static fn(): never => throw new InvalidOption('address', 'takes an IP address, optionally with a zone on IPv6 (fe80::1%en0), not this one')],
])->with(array_keys(Scripted::runners()));

it('lets Cancelled out of the probe', function (Closure $run): void {
    Order::$source = null;

    $seen = $run(static function (): string {
        try {
            return implode(' ', new Order(new FakeClock())->sort(['127.0.0.1', '192.0.2.9']));
        } catch (Cancelled $cancelled) {
            return $cancelled::class;
        }
    });

    expect($seen)->toBe(Cancelled::class);
})->with(Scripted::runners(['192.0.2.9' => static fn(): never => throw new Cancelled()]));
