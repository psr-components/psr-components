<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tls;

it('closes its datagram socket when the task opening the connection is torn down while it sends', function (): void {
    $transport = new class implements Datagrams {
        public bool $closed = false;

        #[Override]
        public function socket()
        {
            return STDIN;
        }

        #[Override]
        public function send(string $datagram): void
        {
            Task::sleep(5);
        }

        #[Override]
        public function receive(): ?string
        {
            return null;
        }

        #[Override]
        public function close(): void
        {
            $this->closed = true;
        }
    };

    expect(static fn() => Tasks::run(static function () use ($transport): void {
        Scope::open(static function (Scope $scope) use ($transport): void {
            $scope->spawn(static fn(): PhpQuicConnection => PhpQuicConnection::connect('127.0.0.1', '127.0.0.1', 443, new Tls(), ['h3'], static fn(): Datagrams => $transport));
            Task::sleep(0.05);
            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class)
        ->and($transport->closed)->toBeTrue();
});
