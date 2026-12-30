<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Mx;
use PsrComponents\Dns\Testing\AssertionFailed;
use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Dns\Testing\InvalidExpectation;
use PsrComponents\Dns\Type;

function fakeResolverAttempt(Closure $call): mixed
{
    try {
        return $call();
    } catch (Throwable $thrown) {
        return $thrown;
    }
}

it('answers resolve() with what returns() was given', function (): void {
    $resolver = new FakeResolver();
    $resolver->returns('example.com', ['192.0.2.1', '2001:DB8:0:0:0:0:0:1']);

    expect($resolver->resolve('example.com'))->toBe(['192.0.2.1', '2001:db8::1']);
});

it('matches a name without regard to letter case or a trailing dot', function (string $asked): void {
    $resolver = new FakeResolver();
    $resolver->returns('Example.COM.', ['192.0.2.1']);
    $resolver->records('example.com', Type::A, [A::of('example.com', '192.0.2.1')]);

    expect($resolver->resolve($asked))->toBe(['192.0.2.1'])
        ->and($resolver->query($asked, 1))->toHaveCount(1);
})->with(['lower' => 'example.com', 'upper' => 'EXAMPLE.COM', 'dotted' => 'example.com.']);

it('throws NameNotFound from resolve() and returns [] from query() for a name it was not told of', function (): void {
    $resolver = new FakeResolver();
    $thrown = fakeResolverAttempt(static fn(): array => $resolver->resolve('Other.Example.'));

    expect($thrown)->toBeInstanceOf(NameNotFound::class)
        ->and($thrown->name)->toBe('Other.Example')
        ->and($resolver->query('other.example', Type::Mx))->toBe([]);
});

it('keeps records apart by type and by name', function (): void {
    $resolver = new FakeResolver();
    $mx = Mx::of('example.com', 10, 'mail.example.com');
    $resolver->records('example.com', Type::Mx, [$mx]);

    expect($resolver->query('example.com', 15))->toBe([$mx])
        ->and($resolver->query('example.com', 1))->toBe([])
        ->and($resolver->query('example.org', 15))->toBe([]);
});

it('makes both resolve() and query() throw what fails() was given', function (): void {
    $resolver = new FakeResolver();
    $failure = new LookupFailed('example.com', 1, []);
    $resolver->returns('example.com', ['192.0.2.1']);
    $resolver->records('example.com', 1, [A::of('example.com', '192.0.2.1')]);
    $resolver->fails('example.com', $failure);

    expect(fakeResolverAttempt(static fn(): array => $resolver->resolve('example.com')))->toBe($failure)
        ->and(fakeResolverAttempt(static fn(): array => $resolver->query('example.com', 1)))->toBe($failure);
});

it('lets a later returns() or records() replace a failure', function (): void {
    $resolver = new FakeResolver();
    $resolver->fails('example.com', new LookupFailed('example.com', 1, []));
    $resolver->returns('example.com', ['192.0.2.1']);
    $resolver->fails('example.org', new LookupFailed('example.org', 1, []));
    $resolver->records('example.org', 1, []);

    expect($resolver->resolve('example.com'))->toBe(['192.0.2.1'])
        ->and($resolver->query('example.org', 1))->toBe([]);
});

it('lets a later fails() replace the addresses and the records', function (): void {
    $resolver = new FakeResolver();
    $resolver->returns('example.com', ['192.0.2.1']);
    $resolver->records('example.com', 1, [A::of('example.com', '192.0.2.1')]);
    $resolver->records('example.com.au', 1, [A::of('example.com.au', '192.0.2.2')]);
    $resolver->fails('example.com', new LookupFailed('example.com', 1, []));
    $resolver->returns('example.com', ['192.0.2.1']);
    $resolver->fails('example.com', new LookupFailed('example.com', 1, []));

    expect($resolver->query('example.com.au', 1))->toHaveCount(1);
});

it('answers an address it is given in its canonical text without a script', function (): void {
    $resolver = new FakeResolver();

    expect($resolver->resolve('2001:DB8::0:1'))->toBe(['2001:db8::1'])
        ->and($resolver->resolve('192.0.2.9'))->toBe(['192.0.2.9']);
});

it('rejects a name that cannot be a DNS name as the real resolver does', function (): void {
    $resolver = new FakeResolver();

    expect(fn() => $resolver->resolve(''))->toThrow(InvalidName::class)
        ->and(fn() => $resolver->query('', 1))->toThrow(InvalidName::class)
        ->and($resolver->resolved())->toBe([])
        ->and($resolver->queried())->toBe([]);
});

it('rejects a type outside 0 to 65535', function (int $type): void {
    expect(fn() => new FakeResolver()->records('example.com', $type, []))->toThrow(InvalidExpectation::class)
        ->and(fn() => new FakeResolver()->assertQueried('example.com', $type))->toThrow(InvalidExpectation::class);
})->with([-1, 65_536]);

it('rejects expectations it cannot honour', function (Closure $set, string $expectation): void {
    $thrown = fakeResolverAttempt(static function () use ($set): void {
        $set(new FakeResolver());
    });

    expect($thrown)->toBeInstanceOf(InvalidExpectation::class)->and($thrown->expectation)->toBe($expectation);
})->with([
    'no addresses' => [static fn(FakeResolver $resolver) => $resolver->returns('example.com', []), 'addresses'],
    'a word for an address' => [static fn(FakeResolver $resolver) => $resolver->returns('example.com', ['localhost']), 'addresses'],
    'a number for an address' => [static fn(FakeResolver $resolver) => $resolver->returns('example.com', [1]), 'addresses'],
    'a bad name for returns' => [static fn(FakeResolver $resolver) => $resolver->returns('', ['192.0.2.1']), 'name'],
    'a bad name for records' => [static fn(FakeResolver $resolver) => $resolver->records('', 1, []), 'name'],
    'a bad name for fails' => [static fn(FakeResolver $resolver) => $resolver->fails('', new RuntimeException()), 'name'],
    'a member that is no record' => [static fn(FakeResolver $resolver) => $resolver->records('example.com', 1, ['192.0.2.1']), 'records'],
    'a record of another type' => [static fn(FakeResolver $resolver) => $resolver->records('example.com', Type::Mx, [A::of('example.com', '192.0.2.1')]), 'records'],
    'a type out of range' => [static fn(FakeResolver $resolver) => $resolver->records('example.com', 70_000, []), 'type'],
    'an assertion on a bad name' => [static fn(FakeResolver $resolver) => $resolver->assertResolved(''), 'name'],
    'a query assertion on a bad name' => [static fn(FakeResolver $resolver) => $resolver->assertQueried('', 1), 'name'],
    'a query assertion on a bad type' => [static fn(FakeResolver $resolver) => $resolver->assertQueried('example.com', -5), 'type'],
]);

it('records what was asked and clears it on reset()', function (): void {
    $resolver = new FakeResolver();
    $resolver->returns('example.com', ['192.0.2.1']);
    $resolver->resolve('example.com');
    $resolver->query('Example.com', Type::Mx);
    fakeResolverAttempt(static fn(): array => $resolver->resolve('missing.example'));

    expect($resolver->resolved())->toBe(['example.com', 'missing.example'])
        ->and($resolver->queried())->toBe([['Example.com', 15]]);

    $resolver->reset();

    expect($resolver->resolved())->toBe([])->and($resolver->queried())->toBe([]);
    $resolver->assertNothingAsked();
});

it('passes assertResolved() for a name resolved in any spelling and fails otherwise', function (): void {
    $resolver = new FakeResolver();
    $resolver->returns('example.com', ['192.0.2.1']);
    $resolver->resolve('Example.COM.');
    $resolver->assertResolved('example.com');

    $failed = fakeResolverAttempt(static fn() => $resolver->assertResolved('example.org'));

    expect($failed)->toBeInstanceOf(AssertionFailed::class)->toBeInstanceOf(AssertionError::class)
        ->and($failed->getMessage())->toBe('Expected resolve() to be called for "example.org". Asked: resolve "Example.COM.".');
});

it('passes assertQueried() for the name and type asked and fails otherwise', function (): void {
    $resolver = new FakeResolver();
    $resolver->query('example.com', Type::Mx);
    $resolver->assertQueried('EXAMPLE.com.', 15);
    $resolver->assertQueried('example.com', Type::Mx);

    $wrongType = fakeResolverAttempt(static fn() => $resolver->assertQueried('example.com', Type::A));
    $wrongName = fakeResolverAttempt(static fn() => $resolver->assertQueried('example.org', 15));
    $unnamed = fakeResolverAttempt(static fn() => new FakeResolver()->assertQueried('example.org', 999));

    expect($wrongType)->toBeInstanceOf(AssertionFailed::class)
        ->and($wrongType->getMessage())->toBe('Expected query() to be called for "example.com" with type 1 (A). Asked: query "example.com" type 15 (Mx).')
        ->and($wrongName)->toBeInstanceOf(AssertionFailed::class)
        ->and($unnamed->getMessage())->toBe('Expected query() to be called for "example.org" with type 999. Nothing was asked.');
});

it('passes assertNothingAsked() before a call and fails after one', function (): void {
    $resolver = new FakeResolver();
    $resolver->returns('example.com', ['192.0.2.1']);
    $resolver->assertNothingAsked();
    $resolver->resolve('example.com');

    $failed = fakeResolverAttempt(static fn() => $resolver->assertNothingAsked());

    expect($failed)->toBeInstanceOf(AssertionFailed::class)
        ->and($failed->getMessage())->toBe('Expected nothing to be asked of the resolver. Asked: resolve "example.com".');
});
