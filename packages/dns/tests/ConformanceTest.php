<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\NameNotFoundExceptionInterface;
use PsrComponents\Dns\Record\Mx;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Resolver;
use PsrComponents\Dns\ResolverExceptionInterface;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Dns\Tests\Support\NameServer;
use PsrComponents\Dns\Tests\Support\Query;

function conformanceAnswer(Query $query): string
{
    $reply = $query->reply();

    return match ($query->name) {
        'example.com' => match ($query->type) {
            1 => $reply->a('192.0.2.1')->bytes(),
            28 => $reply->aaaa('2001:db8::1')->bytes(),
            15 => $reply->record(15, "\x00\x0a\x04mail\x07example\x03com\x00")->bytes(),
            default => $reply->bytes(),
        },
        'empty.example.com' => $reply->bytes(),
        'broken.example.com' => $reply->rcode(2)->bytes(),
        default => $reply->rcode(3)->bytes(),
    };
}

function conformanceOutcome(Closure $call): mixed
{
    try {
        return $call();
    } catch (Throwable $thrown) {
        return $thrown;
    }
}

dataset('resolvers', [
    'real' => static fn(Closure $body): mixed => NameServer::serve(
        conformanceAnswer(...),
        static fn(NameServer $server): mixed => $body(new Resolver(servers: [$server->server], hosts: false)),
    ),
    'fake' => static function (Closure $body): mixed {
        $resolver = new FakeResolver();
        $resolver->returns('example.com', ['192.0.2.1', '2001:db8::1']);
        $resolver->records('example.com', 15, [Mx::of('example.com', 10, 'mail.example.com')]);
        $resolver->fails('broken.example.com', new LookupFailed('broken.example.com', 1, []));

        return $body($resolver);
    },
]);

it('implements the candidate interface', function (Closure $run): void {
    expect($run(static fn(ResolverInterface $resolver): ResolverInterface => $resolver))->toBeInstanceOf(ResolverInterface::class);
})->with('resolvers');

it('resolves a name to its addresses', function (Closure $run): void {
    $addresses = $run(static fn(ResolverInterface $resolver): array => $resolver->resolve('example.com'));

    expect($addresses)->not->toBeEmpty()
        ->and(array_is_list($addresses))->toBeTrue()
        ->and(array_filter($addresses, static fn(mixed $address): bool => !is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false))->toBe([])
        ->and($addresses)->toContain('192.0.2.1')->toContain('2001:db8::1');
})->with('resolvers');

it('throws a name-not-found exception from resolve() for a name that does not exist and for one without addresses', function (Closure $run, string $name): void {
    $thrown = $run(static fn(ResolverInterface $resolver): mixed => conformanceOutcome(static fn(): array => $resolver->resolve($name)));

    expect($thrown)->toBeInstanceOf(NameNotFoundExceptionInterface::class)->toBeInstanceOf(ResolverExceptionInterface::class);
})->with('resolvers')->with(['missing' => 'nothing.example.com', 'empty' => 'empty.example.com']);

it('returns the records of a type', function (Closure $run): void {
    $records = $run(static fn(ResolverInterface $resolver): array => $resolver->query('example.com', 15));

    expect($records)->toHaveCount(1)
        ->and($records[0])->toBeInstanceOf(RecordInterface::class)
        ->and($records[0]->name)->toBe('example.com')
        ->and($records[0]->type)->toBe(15)
        ->and($records[0]->ttl)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($records[0]->data)->toBe("\x00\x0a\x04mail\x07example\x03com\x00");
})->with('resolvers');

it('returns an empty list from query() for a name that does not exist and for one without records', function (Closure $run, string $name): void {
    expect($run(static fn(ResolverInterface $resolver): array => $resolver->query($name, 1)))->toBe([]);
})->with('resolvers')->with(['missing' => 'nothing.example.com', 'empty' => 'empty.example.com']);

it('throws InvalidOption from query() for a type outside 0 to 65535', function (Closure $run, int $type): void {
    $thrown = $run(static fn(ResolverInterface $resolver): mixed => conformanceOutcome(static fn(): array => $resolver->query('example.com', $type)));

    expect($thrown)->toBeInstanceOf(InvalidOption::class)->toBeInstanceOf(ResolverExceptionInterface::class)
        ->and($thrown->option)->toBe('type');
})->with('resolvers')->with([-1, 65_536]);

it('throws a resolver exception that is not a name-not-found one for a name whose servers fail', function (Closure $run, string $method): void {
    $thrown = $run(static fn(ResolverInterface $resolver): mixed => conformanceOutcome(static fn(): array => 'resolve' === $method ? $resolver->resolve('broken.example.com') : $resolver->query('broken.example.com', 1)));

    expect($thrown)->toBeInstanceOf(ResolverExceptionInterface::class)->not->toBeInstanceOf(NameNotFoundExceptionInterface::class);
})->with('resolvers')->with(['resolve' => 'resolve', 'query' => 'query']);
