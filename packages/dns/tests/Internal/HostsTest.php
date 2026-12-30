<?php

declare(strict_types=1);

use PsrComponents\Dns\Internal\Hosts;

function hostsFixture(): Hosts
{
    return Hosts::parse("127.0.0.1 localhost\n::1 localhost ip6-localhost\nfe80::1%lo0 localhost\n192.0.2.10 db.corp.example db # the database\n2001:db8::10 DB\nnot-an-address bogus\n\n# only a comment\n192.0.2.11\n");
}

it('finds the addresses of a name in file order', function (): void {
    expect(hostsFixture()->addresses('db'))->toBe(['192.0.2.10', '2001:db8::10'])
        ->and(hostsFixture()->addresses('DB.'))->toBe(['192.0.2.10', '2001:db8::10'])
        ->and(hostsFixture()->addresses('db.corp.example'))->toBe(['192.0.2.10'])
        ->and(hostsFixture()->addresses('localhost'))->toBe(['127.0.0.1', '::1', 'fe80::1%lo0'])
        ->and(hostsFixture()->addresses('bogus'))->toBe([])
        ->and(hostsFixture()->addresses('missing.example'))->toBe([]);
});

it('finds the names of an address by its binary form', function (): void {
    expect(hostsFixture()->names('192.0.2.10'))->toBe(['db.corp.example', 'db'])
        ->and(hostsFixture()->names('2001:db8:0::10'))->toBe(['DB'])
        ->and(hostsFixture()->names('fe80::1%lo0'))->toBe(['localhost'])
        ->and(hostsFixture()->names('192.0.2.99'))->toBe([])
        ->and(hostsFixture()->names('not an address'))->toBe([])
        ->and(hostsFixture()->names('192.0.2.11'))->toBe([]);
});

it('reads a file whose lines end in CRLF as it reads one whose lines end in LF', function (): void {
    $hosts = Hosts::parse("127.0.0.1 localhost\r\n192.0.2.10 db.corp.example db # the database\r\n2001:db8::10 DB\r\n\r\n# only a comment\r\n");

    expect($hosts->addresses('db'))->toBe(['192.0.2.10', '2001:db8::10'])
        ->and($hosts->addresses('localhost'))->toBe(['127.0.0.1'])
        ->and($hosts->names('192.0.2.10'))->toBe(['db.corp.example', 'db'])
        ->and($hosts->names('2001:db8::10'))->toBe(['DB']);
});

it('reads the empty file', function (): void {
    expect(Hosts::parse('')->addresses('localhost'))->toBe([]);
});
