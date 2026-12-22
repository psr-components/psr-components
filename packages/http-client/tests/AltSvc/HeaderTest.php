<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\AltSvc\Advertisement;
use PsrComponents\Http\Client\Internal\AltSvc\Alternative;
use PsrComponents\Http\Client\Internal\AltSvc\Header;

it('has the limits the specification names', function (): void {
    expect(Header::MAX_LENGTH)->toBe(4096)
        ->and(Header::MAX_ALTERNATIVES)->toBe(16)
        ->and(Header::DEFAULT_MAX_AGE)->toBe(86_400)
        ->and(Header::MAX_AGE)->toBe(2_592_000);
});

it('parses what it accepts', function (string $value, array $alternatives): void {
    expect(Header::parse($value))->toEqual(new Advertisement(false, $alternatives));
})->with([
    'plain h3' => ['h3=":443"', [new Alternative('h3', '', 443, 86_400)]],
    'two alternatives in order' => ['h3=":443"; ma=3600, h3-29=":443"; ma=3600', [new Alternative('h3', '', 443, 3600), new Alternative('h3-29', '', 443, 3600)]],
    'a host is kept' => ['h2="new.example.org:80"', [new Alternative('h2', 'new.example.org', 80, 86_400)]],
    'an IPv6 host loses its brackets' => ['h3="[::1]:8443"', [new Alternative('h3', '::1', 8443, 86_400)]],
    'a percent-encoded protocol is decoded' => ['w%3D%3D=":443"', [new Alternative('w==', '', 443, 86_400)]],
    'lower-case percent escapes' => ['h%33=":443"', [new Alternative('h3', '', 443, 86_400)]],
    'whitespace, a quoted ma and persist' => ['h3 = ":443" ; ma = "60" ; persist=1', [new Alternative('h3', '', 443, 60)]],
    'an upper-case parameter name' => ['h3=":443"; MA=30', [new Alternative('h3', '', 443, 30)]],
    'ma beyond the cap' => ['h3=":443"; ma=99999999999999999999', [new Alternative('h3', '', 443, 2_592_000)]],
    'ma at the cap' => ['h3=":443"; ma=2592000', [new Alternative('h3', '', 443, 2_592_000)]],
    'ma above the cap' => ['h3=":443"; ma=2592001', [new Alternative('h3', '', 443, 2_592_000)]],
    'ma of zero' => ['h3=":443"; ma=0', [new Alternative('h3', '', 443, 0)]],
    'ma with leading zeros' => ['h3=":443"; ma=0000000000000060', [new Alternative('h3', '', 443, 60)]],
    'a quoted-pair in the authority' => ['h3="\\:443"', [new Alternative('h3', '', 443, 86_400)]],
    'an escaped quote in a parameter' => ['h3=":443"; x="a\\"b"', [new Alternative('h3', '', 443, 86_400)]],
    'an unknown token parameter' => ['h3=":443"; foo=bar', [new Alternative('h3', '', 443, 86_400)]],
    'the highest port' => ['h3=":65535"', [new Alternative('h3', '', 65_535, 86_400)]],
    'the lowest port' => ['h3=":1"', [new Alternative('h3', '', 1, 86_400)]],
    'empty list elements' => [', ,h3=":443",,', [new Alternative('h3', '', 443, 86_400)]],
    'tabs as whitespace' => ["\th3=\":443\"\t;\tma=5\t", [new Alternative('h3', '', 443, 5)]],
]);

it('parses clear', function (string $value): void {
    expect(Header::parse($value))->toEqual(new Advertisement(true, []));
})->with(['clear', ' clear ', "\tclear"]);

it('considers only the first sixteen alternatives', function (): void {
    $value = implode(', ', array_map(static fn(int $port): string => sprintf('h3=":%d"', $port), range(1, 17)));
    $parsed = Header::parse($value);

    expect($parsed)->toBeInstanceOf(Advertisement::class)
        ->and($parsed->clear)->toBeFalse()
        ->and(array_map(static fn(Alternative $alternative): int => $alternative->port, $parsed->alternatives))->toBe(range(1, 16));
});

it('still rejects a violation after the sixteenth alternative', function (): void {
    $value = implode(', ', array_map(static fn(int $port): string => sprintf('h3=":%d"', $port), range(1, 16))) . ', h3=:1';

    expect(Header::parse($value))->toBeNull();
});

it('ignores what breaks the grammar', function (string $value): void {
    expect(Header::parse($value))->toBeNull();
})->with([
    'nothing' => [''],
    'only whitespace' => ['  '],
    'only commas' => [','],
    'an unquoted authority' => ['h3=:443'],
    'port zero' => ['h3=":0"'],
    'port above 65535' => ['h3=":65536"'],
    'a port that is not digits' => ['h3=":44x"'],
    'an empty authority' => ['h3=""'],
    'an authority without a port' => ['h3="example.org"'],
    'an empty port' => ['h3="example.org:"'],
    'a port too long to be one' => ['h3=":000443"'],
    'a negative ma' => ['h3=":443"; ma=-1'],
    'a fractional ma' => ['h3=":443"; ma=1.5'],
    'an empty ma' => ['h3=":443"; ma='],
    'a quoted ma that is not digits' => ['h3=":443"; ma="x"'],
    'clear among alternatives' => ['clear, h3=":443"'],
    'alternatives before clear' => ['h3=":443", clear'],
    'clear with a parameter' => ['clear; ma=1'],
    'Clear' => ['Clear'],
    'a missing equals sign' => ['h3":443"'],
    'a bare token' => ['h3'],
    'an unterminated quote' => ['h3=":443'],
    'a backslash ending the value' => ['h3=":443\\'],
    'a control character in a quote' => ["h3=\":4\x0143\""],
    'an escaped control character' => ["h3=\":4\\\x0143\""],
    'DEL in a quote' => ["h3=\":4\x7f43\""],
    'a bad percent escape' => ['h%zz=":443"'],
    'a truncated percent escape' => ['h3%=":443"'],
    'a percent escape cut short' => ['h3%3=":443"'],
    'an empty protocol' => ['=":443"'],
    'a separator in the protocol' => ['h(3=":443"'],
    'a parameter without a value' => ['h3=":443"; ma'],
    'a parameter with an empty name' => ['h3=":443"; =1'],
    'a dangling semicolon' => ['h3=":443";'],
    'an empty parameter value' => ['h3=":443"; x='],
    'a space inside a token value' => ['h3=":443"; x=a b'],
    'text after the alternative' => ['h3=":443" x'],
    'a bad alternative after a good one' => ['h3=":443", h2=:1'],
    'an unclosed IPv6 bracket' => ['h3="[::1:443"'],
    'an IPv6 host that is not an address' => ['h3="[zz]:443"'],
    'an unbracketed IPv6 host' => ['h3="::1:443"'],
    'a host with a slash' => ['h3="a/b:443"'],
    'a host with a space' => ['h3="a b:443"'],
]);

it('ignores a value over 4,096 bytes and parses the same value at 4,096', function (): void {
    $value = 'h3=":443"; x="' . str_repeat('a', 4096 - 14 - 1) . '"';

    expect(strlen($value))->toBe(4096)
        ->and(Header::parse($value))->toEqual(new Advertisement(false, [new Alternative('h3', '', 443, 86_400)]))
        ->and(Header::parse($value . ' '))->toBeNull();
});
