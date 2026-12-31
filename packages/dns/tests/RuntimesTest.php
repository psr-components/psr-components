<?php

declare(strict_types=1);

use PsrComponents\Async\Runtime;
use PsrComponents\Async\Tests\Support\Script;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Txt;
use PsrComponents\Dns\Resolver;
use PsrComponents\Dns\Type;

function runtimesAddress(string $name): string
{
    return '192.0.2.' . (1 + crc32($name) % 250);
}

/**
 * @template T
 * @param Closure(int): T $body
 * @return T
 */
function runtimesServed(Closure $body): mixed
{
    $server = proc_open([PHP_BINARY, __DIR__ . '/Support/server.php'], [1 => ['pipe', 'w']], $pipes);

    if ($server === false) {
        throw new RuntimeException('The name server could not be started.');
    }

    try {
        stream_set_blocking($pipes[1], false);
        $said = '';
        $until = microtime(true) + 10.0;

        while (!str_contains($said, "\n") && ($left = (int) (($until - microtime(true)) * 1_000_000)) > 0) {
            $ready = [$pipes[1]];
            $write = $except = null;

            if ((int) stream_select($ready, $write, $except, intdiv($left, 1_000_000), $left % 1_000_000) === 0) {
                continue;
            }

            $bytes = fread($pipes[1], 64);

            if ($bytes === '' || $bytes === false) {
                break;
            }

            $said .= $bytes;
        }

        $port = (int) $said;

        if (!str_contains($said, "\n") || $port === 0) {
            throw new RuntimeException(\sprintf('The name server gave no port within 10 s; it wrote %s.', json_encode($said)));
        }

        return $body($port);
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
}

/** @return list<string> */
function runtimesQuery(Resolver $resolver, string $name, Type $type): array
{
    return array_map(static fn(object $record): string => match (true) {
        $record instanceof A => $record->address,
        $record instanceof Txt => $record->text,
        default => $record::class,
    }, $resolver->query($name, $type));
}

/** @return array{int, string, string} */
function runtimesScript(string $body): array
{
    $imports = <<<'PHP'
        use PsrComponents\Async\Io;
        use PsrComponents\Async\Tests\Support\Forks;
        use PsrComponents\Dns\Record\A;
        use PsrComponents\Dns\Record\Txt;
        use PsrComponents\Dns\Resolver;
        use PsrComponents\Dns\Type;

        PHP;
    $prelude = <<<'PHP'
        $parent = getmypid();
        $server = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w']], $pipes);
        $port = $server === false ? 0 : (int) fgets($pipes[1]);

        if ($port === 0) {
            echo "the name server gave no port\n";

            exit(1);
        }

        $ask = static fn(Resolver $resolver, string $name, Type $type): string => implode(' ', array_map(static fn(object $record): string => match (true) {
            $record instanceof A => $record->address,
            $record instanceof Txt => $record->text,
            default => $record::class,
        }, $resolver->query($name, $type)));

        PHP;
    $given = sprintf("\$script = %s;\n", var_export(__DIR__ . '/Support/server.php', true));

    return Script::run($imports . $given . $prelude . $body);
}

it('gives a child forked after its parent used a TCP connection a connection of its own, and leaves the parent its own', function (): void {
    $body = <<<'PHP'
        try {
            $resolver = new Resolver(servers: ["127.0.0.1:{$port}"], hosts: false);
            echo $ask($resolver, 'tc.parent.test', Type::A), "\n";
            $pid = pcntl_fork();

            if ($pid === 0) {
                echo $ask($resolver, 'tc.child.test', Type::A), "\n";

                exit(0);
            }

            $status = Forks::reap($pid);
            echo pcntl_wifexited($status) ? 'child exited ' . pcntl_wexitstatus($status) : "child ended with status {$status}", "\n";
            echo $ask($resolver, 'tc.again.test', Type::A), "\n";
            echo $ask($resolver, 'connections.server.test', Type::Txt), "\n";
        } finally {
            if (getmypid() === $parent) {
                proc_terminate($server);
                proc_close($server);
            }
        }
        PHP;

    expect(runtimesScript($body))->toBe([0, implode("\n", [runtimesAddress('tc.parent.test'), runtimesAddress('tc.child.test'), 'child exited 0', runtimesAddress('tc.again.test'), '2']) . "\n", '']);
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('answers in a child forked from a parent that made the resolver and waited on a stream of its own before the fork', function (): void {
    $body = <<<'PHP'
        try {
            $resolver = new Resolver(servers: ["127.0.0.1:{$port}"], hosts: false);
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            echo Io::readable($pair[0], 0) ? 'readable' : 'not readable', "\n";
            $pid = pcntl_fork();

            if ($pid === 0) {
                echo $ask($resolver, 'one.test', Type::A), "\n";

                exit(0);
            }

            $status = Forks::reap($pid);
            echo pcntl_wifexited($status) ? 'child exited ' . pcntl_wexitstatus($status) : "child ended with status {$status}", "\n";
        } finally {
            if (getmypid() === $parent) {
                proc_terminate($server);
                proc_close($server);
            }
        }
        PHP;

    expect(runtimesScript($body))->toBe([0, implode("\n", ['not readable', runtimesAddress('one.test'), 'child exited 0']) . "\n", '']);
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('answers outside any runtime, over UDP and over TCP', function (): void {
    $seen = runtimesServed(static function (int $port): array {
        $resolver = new Resolver(servers: ["127.0.0.1:{$port}"], hosts: false);

        return [$resolver->resolve('one.test'), runtimesQuery($resolver, 'tc.two.test', Type::A)];
    });

    expect($seen)->toBe([[runtimesAddress('one.test')], [runtimesAddress('tc.two.test')]]);
});

it('keeps one TCP connection from one runtime to the next', function (): void {
    $seen = runtimesServed(static function (int $port): array {
        $resolver = new Resolver(servers: ["127.0.0.1:{$port}"], hosts: false);
        $first = new Runtime()->run(static fn(): array => runtimesQuery($resolver, 'tc.first.test', Type::A));
        $second = new Runtime()->run(static fn(): array => runtimesQuery($resolver, 'tc.second.test', Type::A));

        return [$first, $second, runtimesQuery($resolver, 'connections.server.test', Type::Txt)];
    });

    expect($seen)->toBe([[runtimesAddress('tc.first.test')], [runtimesAddress('tc.second.test')], ['1']]);
});

it('asks its server again through resolve() in a second runtime after the first has ended, and outside any runtime', function (): void {
    $seen = runtimesServed(static function (int $port): array {
        $resolver = new Resolver(servers: ["127.0.0.1:{$port}"], hosts: false);
        $first = new Runtime()->run(static fn(): array => $resolver->resolve('first.runtime.test'));
        $second = new Runtime()->run(static fn(): array => $resolver->resolve('second.runtime.test'));

        return [$first, $second, Runtime::running(), $resolver->resolve('outside.runtime.test')];
    });

    expect($seen)->toBe([[runtimesAddress('first.runtime.test')], [runtimesAddress('second.runtime.test')], false, [runtimesAddress('outside.runtime.test')]]);
});
