<?php

declare(strict_types=1);

use PsrComponents\Async\Tests\Support\Script;

dataset('openers', ['tcp-connect', 'udp-connect', 'udp-connect-inferred', 'udp-bind', 'tcp-listen', 'unix-listen', 'unix-connect', 'accept0', 'tls', 'io-first']);

dataset('arrangements', ['outside', 'run', 'between', 'two']);

it('lets a forked child open a socket and use it while its parent keeps a connection it waited on before the fork', function (string $opener, string $arrangement): void {
    $imports = <<<'PHP'
        use PsrComponents\Async\Internal\Extensions;
        use PsrComponents\Async\Io;
        use PsrComponents\Async\Net\Certificate;
        use PsrComponents\Async\Net\Connection;
        use PsrComponents\Async\Net\Tcp;
        use PsrComponents\Async\Net\TlsClient;
        use PsrComponents\Async\Net\TlsServer;
        use PsrComponents\Async\Net\Udp;
        use PsrComponents\Async\Net\Unix;
        use PsrComponents\Async\Runtime;
        use PsrComponents\Async\Tests\Support\Carriers;
        use PsrComponents\Async\Tests\Support\Certificates;
        use PsrComponents\Async\Tests\Support\Forks;

        PHP;
    $body = <<<'PHP'
        $parent = getmypid();
        $server = proc_open([PHP_BINARY, $echo], [1 => ['pipe', 'w']], $pipes);
        $port = $server === false ? 0 : (int) fgets($pipes[1]);

        if ($port === 0) {
            echo "the echo server gave no port\n";

            exit(1);
        }

        $runtime = new Runtime();
        $path = Carriers::path();
        $held = [];
        $kept = null;

        $place = static function (string $where, Closure $call) use (&$runtime): ?string {
            if ($where === 'in the run') {
                return $runtime->run($call);
            }

            if ($where === 'direct, once the runtime is dropped') {
                $runtime = null;
                gc_collect_cycles();
            }

            return $call();
        };

        $attempt = static function (string $act, string $where, Closure $call) use ($place): ?string {
            try {
                $failure = $place($where, $call);
            } catch (Throwable $thrown) {
                return "{$act}, {$where}, threw " . $thrown::class . ': ' . $thrown->getMessage();
            }

            return $failure === null ? null : "{$act}, {$where}, failed: {$failure}";
        };

        $expect = static fn(mixed $got, mixed $wanted, string $call): ?string => $got === $wanted ? null : "{$call} gave " . var_export($got, true);

        $exchange = static function (Connection $connection, string $bytes) use ($expect): ?string {
            $connection->write($bytes);

            return $expect($connection->read(timeout: 1), $bytes, 'read()');
        };

        $echoed = static function () use (&$kept, $port, $exchange): ?string {
            $kept ??= Tcp::connect('127.0.0.1', $port, timeout: 1);

            return $exchange($kept, 'p');
        };

        $connect = static function (string $bytes) use ($port, $exchange, &$held): ?string {
            $held['connection'] = Tcp::connect('127.0.0.1', $port, timeout: 1);

            return $exchange($held['connection'], $bytes);
        };

        $accept = static function (string $bytes) use ($expect, &$held): ?string {
            $held['clients'][] = $client = stream_socket_client($held['target']);
            fwrite($client, $bytes);
            $accepted = $held['listener']->accept(timeout: 1) ?? throw new RuntimeException('accept() gave no connection');

            return $expect($accepted->read(timeout: 1), $bytes, 'read()');
        };

        $received = static function (string $bytes) use ($expect, &$held): ?string {
            fwrite($held['plain'], $bytes);

            return $expect($held['udp']->receive(timeout: 1), $bytes, 'receive()');
        };

        $sent = static function (string $bytes) use ($expect, &$held): ?string {
            $sent = $held['udp']->send($bytes, timeout: 1);

            if ($sent !== true) {
                return $expect($sent, true, 'send()');
            }

            return $expect($held['udp']->receive(timeout: 1), $bytes, 'receive()') ?? $expect($held['udp']->receive(timeout: 0), null, 'receive(timeout: 0)');
        };

        $written = static function (string $bytes) use ($expect, &$held): ?string {
            fwrite($held['peer'], $bytes);

            return $expect($held['connection']->read(timeout: 1), $bytes, 'read()');
        };

        $secured = static function (string $bytes) use ($expect, &$held): ?string {
            $certificates = $held['certificates'];

            return Scope::open(static function (Scope $scope) use ($bytes, $expect, $certificates): ?string {
                $listener = Tcp::listen('127.0.0.1', 0);
                $reading = $scope->spawn(static function () use ($listener, $certificates): ?string {
                    $accepted = $listener->accept(timeout: 2) ?? throw new RuntimeException('accept() gave no connection');
                    $accepted->secure(new TlsServer(new Certificate($certificates->chain, $certificates->key)), timeout: 2);

                    return $accepted->read(timeout: 2);
                });
                $client = Tcp::connect('127.0.0.1', (int) $listener->port, tls: new TlsClient(caFile: $certificates->chain), timeout: 2);
                $client->write($bytes);

                return $expect($reading->await(), $bytes, "the server's read()");
            });
        };

        $acts = [
            'tcp-connect' => [$connect, static function (string $bytes) use ($exchange, &$held): ?string {
                return $exchange($held['connection'], $bytes);
            }],
            'udp-connect' => [static function (string $bytes) use ($port, $sent, &$held): ?string {
                $held['udp'] = Udp::connect('127.0.0.1', $port);

                return $sent($bytes);
            }, $sent],
            'udp-connect-inferred' => [static function (string $bytes) use ($port, $sent, &$held): ?string {
                Extensions::$hidden = ['sockets'];
                $held['udp'] = Udp::connect('127.0.0.1', $port);

                return $sent($bytes);
            }, $sent],
            'udp-bind' => [static function (string $bytes) use ($received, &$held): ?string {
                $held['udp'] = Udp::bind('127.0.0.1', 0);
                $held['plain'] = stream_socket_client('udp://' . $held['udp']->local);

                return $received($bytes);
            }, $received],
            'tcp-listen' => [static function (string $bytes) use ($accept, &$held): ?string {
                $held['listener'] = Tcp::listen('127.0.0.1', 0);
                $held['target'] = 'tcp://' . $held['listener']->local;

                return $accept($bytes);
            }, $accept],
            'unix-listen' => [static function (string $bytes) use ($accept, $path, &$held): ?string {
                $held['listener'] = Unix::listen($path);
                $held['target'] = 'unix://' . $path;

                return $accept($bytes);
            }, $accept],
            'unix-connect' => [static function (string $bytes) use ($written, $path, &$held): ?string {
                $held['connection'] = Unix::connect($path, timeout: 1);
                $held['peer'] = stream_socket_accept($held['server'], 1);

                return $written($bytes);
            }, $written],
            'accept0' => [static function (string $bytes) use ($written, &$held): ?string {
                $held['connection'] = $held['listener']->accept(timeout: 0) ?? throw new RuntimeException('accept() gave no connection');
                $held['peer'] = $held['client'];

                return $written($bytes);
            }, $written],
            'tls' => [$secured, $secured],
            'io-first' => [static function () use ($expect, &$held): ?string {
                return $expect(Io::readable($held['pair'][0], 0), false, 'Io::readable()');
            }, $connect],
        ];

        $prepare = static function () use ($opener, $path, &$held): void {
            if ($opener === 'unix-connect') {
                $held['server'] = stream_socket_server('unix://' . $path);
            } elseif ($opener === 'accept0') {
                $held['listener'] = Tcp::listen('127.0.0.1', 0);
                $held['client'] = stream_socket_client('tcp://' . $held['listener']->local);
                usleep(50_000);
            } elseif ($opener === 'tls') {
                $held['certificates'] = Certificates::issue(['localhost'], ['127.0.0.1']);
            } elseif ($opener === 'io-first') {
                $held['pair'] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            }
        };

        $plans = [
            'outside' => [['direct'], 'direct', ['direct'], 'direct'],
            'run' => [['direct'], 'direct', ['direct'], 'direct'],
            'between' => [['in the run'], 'direct', ['in the run'], 'in the run'],
            'two' => [['direct', 'in the run'], 'in the run', ['direct', 'in the run', 'direct, once the runtime is dropped'], 'direct'],
        ];
        [$before, $first, $second, $after] = $plans[$arrangement];
        [$opening, $again] = $acts[$opener];

        $main = static function () use ($before, $first, $second, $after, $opening, $again, $attempt, $echoed, $prepare): string {
            $failure = null;

            foreach ($before as $where) {
                $failure ??= $attempt("the parent's echo before the fork", $where, $echoed);
            }

            if ($failure !== null) {
                return $failure;
            }

            $prepare();
            $pid = pcntl_fork();

            if ($pid === 0) {
                $failure = $attempt("the child's first act", $first, static fn(): ?string => $opening('hello'));

                foreach ($second as $where) {
                    $failure ??= $attempt("the child's second act", $where, static fn(): ?string => $again('again'));
                }

                echo $failure ?? 'child ok', "\n";

                exit($failure === null ? 0 : 1);
            }

            $failure = $attempt("the parent's echo while the child lives", $after, $echoed);
            $status = Forks::reap($pid);

            if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                $failure ??= "the child ended with status {$status}";
            }

            return $failure ?? $attempt("the parent's echo after the child", $after, $echoed) ?? 'parent ok';
        };

        try {
            $said = $arrangement === 'run' ? $runtime->run($main) : $main();
        } finally {
            if (getmypid() === $parent) {
                proc_terminate($server);
                proc_close($server);

                if (file_exists($path)) {
                    unlink($path);
                }
            }
        }

        echo $said, "\n";

        exit($said === 'parent ok' ? 0 : 1);
        PHP;
    $given = sprintf("\$echo = %s;\n\$opener = %s;\n\$arrangement = %s;\n", var_export(dirname(__DIR__) . '/Support/echo.php', true), var_export($opener, true), var_export($arrangement, true));
    [$status, $stdout, $stderr] = Script::run($imports . $given . $body);

    expect([$status, $stdout, $stderr])->toBe([0, "child ok\nparent ok\n", '']);
})->with('openers')->with('arrangements')->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('wakes a parent task parked in a read before the fork with bytes that arrive after its child has opened sockets of its own and exited', function (): void {
    $script = <<<'PHP'
        use PsrComponents\Async\Net\Tcp;
        use PsrComponents\Async\Runtime;
        use PsrComponents\Async\Tests\Support\Forks;

        $parent = getmypid();
        $said = new Runtime()->run(static fn(): string => Scope::open(static function (Scope $scope): string {
            $listener = Tcp::listen('127.0.0.1', 0);
            $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
            $accepted = $listener->accept(timeout: 1) ?? throw new RuntimeException('accept() gave no connection');
            $reader = $scope->spawn(static fn(): ?string => $accepted->read(timeout: 5));
            Task::sleep(0.05);
            $pid = pcntl_fork();

            if ($pid === 0) {
                $own = Tcp::listen('127.0.0.1', 0);
                $mine = Tcp::connect('127.0.0.1', (int) $own->port, timeout: 1);
                $peer = $own->accept(timeout: 1) ?? throw new RuntimeException("the child's accept() gave no connection");
                $mine->write('child');
                $got = $peer->read(timeout: 1);
                echo $got === 'child' ? "child ok\n" : 'the child read ' . var_export($got, true) . "\n";

                exit($got === 'child' ? 0 : 1);
            }

            $status = Forks::reap($pid);

            if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                return "the child ended with status {$status}";
            }

            Task::sleep(0.05);
            $client->write('late');
            $got = $reader->await();

            return $got === 'late' ? 'parent ok' : 'the parked read gave ' . var_export($got, true);
        }));

        if (getmypid() === $parent) {
            echo $said, "\n";
        }

        exit($said === 'parent ok' ? 0 : 1);
        PHP;
    [$status, $stdout, $stderr] = Script::run($script);

    expect([$status, $stdout, $stderr])->toBe([0, "child ok\nparent ok\n", '']);
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');
