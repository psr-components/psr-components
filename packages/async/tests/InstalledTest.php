<?php

declare(strict_types=1);

use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Installed;

it('runs tasks, sleeps and TCP, Unix and UDP sockets in a process whose autoloader knows only the src of async, of its siblings and of the PSR packages', function (): void {
    $unix = in_array('unix', stream_get_transports(), true);
    [$status, $stdout, $stderr] = Installed::run('async', <<<'PHP'
        use PsrComponents\Async\Net\Connection;
        use PsrComponents\Async\Net\Listener;
        use PsrComponents\Async\Net\Tcp;
        use PsrComponents\Async\Net\Udp;
        use PsrComponents\Async\Net\Unix;
        use PsrComponents\Async\Runtime;
        use PsrComponents\Async\Scope;
        use PsrComponents\Async\Task;

        $exchange = static function (Scope $scope, Listener $listener, Closure $connect): array {
            $accepting = $scope->spawn(static fn(): ?Connection => $listener->accept(timeout: 5));
            $client = $connect();
            $server = $accepting->await() ?? throw new RuntimeException('Nothing was accepted.');
            $client->write('ping');
            $request = $server->read(timeout: 5);
            $server->write('pong');
            $reply = $client->read(timeout: 5);
            $client->close();
            $server->close();
            $listener->close();

            return [$request, $reply];
        };

        $seen = new Runtime()->run(static fn(): array => Scope::open(static function (Scope $scope) use ($exchange, $argv): array {
            $sleeper = $scope->spawn(static function (): string {
                Task::sleep(0.01);

                return 'slept';
            });
            $tcp = Tcp::listen('127.0.0.1', 0);
            $seen = $exchange($scope, $tcp, static fn(): Connection => Tcp::connect('127.0.0.1', (int) $tcp->port, timeout: 5));

            if ($argv[1] !== '') {
                $unix = Unix::listen($argv[1]);
                $seen = [...$seen, ...$exchange($scope, $unix, static fn(): Connection => Unix::connect($argv[1], timeout: 5))];
            }

            $bound = Udp::bind('127.0.0.1', 0);
            $connected = Udp::connect('127.0.0.1', (int) substr((string) strrchr($bound->local, ':'), 1));
            $connected->send('hello');
            [$datagram, $from] = $bound->receiveFrom(timeout: 5) ?? throw new RuntimeException('No datagram arrived.');
            $bound->send('back', $from);
            $seen = [...$seen, $datagram, $connected->receive(timeout: 5), $sleeper->await()];
            $connected->close();
            $bound->close();

            return $seen;
        }, timeout: 10));

        echo implode(' ', $seen), "\n";
        PHP, $unix ? Carriers::path() : '');

    expect($stdout . $stderr)->toBe(($unix ? 'ping pong ping pong' : 'ping pong') . " hello back slept\n")
        ->and($status)->toBe(0);
});
