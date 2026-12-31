<?php

declare(strict_types=1);

use PsrComponents\Async\Runtime;
use PsrComponents\Dns\Resolver;
use PsrComponents\Dns\ResolverExceptionInterface;
use PsrComponents\Http\Client\Internal\Io\BlockingLookupFailed;
use PsrComponents\Http\Client\Internal\Io\BlockingResolver;
use PsrComponents\Http\Client\Internal\Io\Resolvers;

it('gives every client of the process one resolver', fn() => expect(Resolvers::shared())->toBe(Resolvers::shared()));

it('chooses by OS family, PHP\'s blocking lookup on Windows and Resolver::system() elsewhere', function (string $family, string $class): void {
    expect(Resolvers::for($family))->toBeInstanceOf($class);
})->with(['Windows' => ['Windows', BlockingResolver::class], 'Linux' => ['Linux', Resolver::class], 'Darwin' => ['Darwin', Resolver::class], 'BSD' => ['BSD', Resolver::class]]);

it('makes the shared resolver for this OS family', fn() => expect(Resolvers::shared())->toBeInstanceOf(Resolvers::for(PHP_OS_FAMILY)::class));

it('keeps the shared resolver working from one runtime to the next and outside any runtime', function (): void {
    $resolver = Resolvers::shared();
    $first = new Runtime()->run(static fn(): array => $resolver->resolve('localhost'));
    $second = new Runtime()->run(static fn(): array => $resolver->resolve('localhost'));
    $outside = $resolver->resolve('localhost');

    expect(Runtime::running())->toBeFalse()
        ->and($first)->toContain('127.0.0.1')
        ->and($second)->toContain('127.0.0.1')
        ->and($outside)->toContain('127.0.0.1');
});

it('resolves localhost through PHP\'s lookup on any system', fn() => expect(new BlockingResolver()->resolve('localhost'))->toContain('127.0.0.1'));

it('resolves IPv4 alone through gethostbynamel() where ext-sockets is missing', function (): void {
    $addresses = new BlockingResolver(sockets: false)->resolve('localhost');

    expect($addresses)->toContain('127.0.0.1')
        ->and(array_filter($addresses, static fn(string $address): bool => filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false))->toBe([]);
});

it('returns an IP address as given, with no lookup', function (bool $sockets): void {
    expect([new BlockingResolver($sockets)->resolve('127.0.0.1'), new BlockingResolver($sockets)->resolve('::1')])->toBe([['127.0.0.1'], ['::1']]);
})->with(['with ext-sockets' => [true], 'without ext-sockets' => [false]]);

it('throws BlockingLookupFailed, a ResolverExceptionInterface naming the name, when PHP\'s lookup finds nothing', function (bool $sockets): void {
    if ($sockets && !function_exists('socket_addrinfo_lookup')) {
        $this->markTestSkipped('needs ext-sockets');
    }

    $name = implode('.', array_fill(0, 5, str_repeat('a', 63)));
    $thrown = null;

    try {
        new BlockingResolver($sockets)->resolve($name);
    } catch (BlockingLookupFailed $failed) {
        $thrown = $failed;
    }

    expect($thrown)->toBeInstanceOf(ResolverExceptionInterface::class)
        ->and($thrown?->name)->toBe($name)
        ->and($thrown?->getMessage())->toContain($name)->toContain('new Resolver(');
})->with(['with ext-sockets' => [true], 'without ext-sockets' => [false]]);

it('refuses query(), saying to pass a Resolver with servers', function (): void {
    $thrown = null;

    try {
        new BlockingResolver()->query('example.com', 1);
    } catch (BlockingLookupFailed $failed) {
        $thrown = $failed;
    }

    expect($thrown)->toBeInstanceOf(ResolverExceptionInterface::class)
        ->and($thrown?->name)->toBe('example.com')
        ->and($thrown?->getMessage())->toContain('new Resolver(');
});
