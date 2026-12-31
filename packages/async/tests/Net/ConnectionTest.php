<?php

declare(strict_types=1);

use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Testing\Loopback;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\ScriptedOperations;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Virtual;

it('throws DescriptorLimit from the first read that has to wait on stream_select, and not from one that does not', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $files = [];

    try {
        for ($i = 0; $i < 1_030; ++$i) {
            $files[] = fopen(__FILE__, 'r');
        }

        new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static function (): void {
            [$a, $b] = Sockets::pair();
            $b->write('ready');

            expect($a->read())->toBe('ready')
                ->and($a->read(timeout: 0))->toBeNull()
                ->and(static fn() => $a->read(timeout: 0.01))->toThrow(static function (DescriptorLimit $error): void {
                    expect($error->limit)->toBe(1_024);
                });
        });
    } finally {
        array_map(fclose(...), array_filter($files, is_resource(...)));
        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }
})->skip(!function_exists('posix_setrlimit'), 'cannot raise the descriptor limit to 1,200');

it('throws ConnectionLost when the peer resets the connection, and from then on', function (Closure $run): void {
    $run(static function (): void {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        expect($listener)->not->toBeFalse();
        $client = stream_socket_client('tcp://' . stream_socket_get_name($listener, false));
        $server = stream_socket_accept($listener, 5);
        fclose($listener);
        expect($client)->not->toBeFalse()->and($server)->not->toBeFalse();
        $a = Sockets::adopt($client);
        $a->write('unread');
        expect(Sockets::arrived($server, 'unread'))->toBeTrue();
        fclose($server);

        expect(static fn() => $a->read())->toThrow(static function (ConnectionLost $lost) use ($a): void {
            expect($lost->remote)->toBe($a->remote)->and($lost->cut)->toBeFalse();
        })
            ->and(static fn() => $a->read())->toThrow(ConnectionLost::class);
    });
})->with(Backends::runners());

it('owes the bytes of a writeSome that another failure ends after it tried to write, so the connection is never left neither cut nor owing', function (Closure $run): void {
    [$thrown, $refused, $received] = $run(static function (): array {
        [$near, $far] = Pairs::sockets();
        $via = new ScriptedOperations(new StreamOperations(), []);
        $client = new Connection(new Socket($via, $near, 'near', 'far'));
        $peer = Sockets::adopt($far);
        $via->writing = static function (Socket $socket): never {
            $socket->cut = true;

            throw new RuntimeException('failed after OpenSSL took a record');
        };
        $thrown = null;

        try {
            $client->writeSome('abc');
        } catch (RuntimeException $failed) {
            $thrown = $failed->getMessage();
        }

        $via->writing = null;
        $refused = null;

        try {
            $client->writeSome('zzz', timeout: 0);
        } catch (InvalidOption $refusal) {
            $refused = $refusal->option;
        }

        $client->write('abcd');

        return [$thrown, $refused, Sockets::receive($peer, 4)];
    });

    expect($thrown)->toBe('failed after OpenSSL took a record')
        ->and($refused)->toBe('bytes')
        ->and($received)->toBe('abcd');
})->with(Backends::runners());

it('hands exactly the owed bytes first after a short count, and the rest only once they are counted, to a stream that finishes a held record and stalls on the next as OpenSSL does', function (Closure $run): void {
    [$handed, $counts, $hidden, $delivered, $counted] = $run(static function (): array {
        [$near, $far] = Pairs::sockets();
        $via = new ScriptedOperations(new StreamOperations(), []);
        $client = new Connection(new Socket($via, $near, 'near', 'far'));
        $held = null;
        $hidden = false;
        $delivered = '';
        $handed = [];
        $script = ['take', 'finish', 'none', 'finish', 'take', 'finish', 'all'];
        $via->writing = static function (Socket $socket, string $bytes, int $offset) use (&$held, &$hidden, &$delivered, &$handed, &$script): int {
            $chunk = substr($bytes, $offset, 262_144);
            $handed[] = $chunk;
            $action = array_shift($script);

            if ($held !== null && !str_starts_with($chunk, $held)) {
                throw new RuntimeException('OpenSSL was handed a buffer that does not begin with the record it holds.');
            }

            if ($action === 'finish' && $held !== null) {
                $delivered .= $held;
                $finished = strlen($held);
                $held = null;

                if (strlen($chunk) > $finished) {
                    $held = substr($chunk, $finished, 16_384);
                    $hidden = true;

                    return 0;
                }

                return $finished;
            }

            if ($action === 'take') {
                $delivered .= substr($chunk, 0, 16_384);
                $held = substr($chunk, 16_384, 16_384);

                return 16_384;
            }

            if ($action === 'all') {
                $delivered .= $chunk;

                return strlen($chunk);
            }

            $held = substr($chunk, 0, 16_384);

            return 0;
        };
        $x = str_repeat('x', 40_000);
        $counts = [$client->writeSome($x, timeout: 0)];
        $counted = substr($x, 0, $counts[0]);
        $y = substr($x, $counts[0], 16_384) . str_repeat('y', 30_000);
        $counts[] = $client->writeSome($y, timeout: 0);
        $counted .= substr($y, 0, $counts[1]);
        $z = substr($y, $counts[1], 16_384) . str_repeat('z', 50_000);
        $counts[] = $client->writeSome($z, timeout: 0);
        $counted .= substr($z, 0, $counts[2]);
        $w = substr($z, $counts[2], 16_384) . str_repeat('w', 20_000);
        $client->write($w, timeout: 1);
        $counted .= $w;

        return [array_map(static fn(string $chunk): string => $chunk[0] . strlen($chunk), $handed), $counts, $hidden, $delivered, $counted];
    });

    expect($handed)->toBe(['x40000', 'x16384', 'y30000', 'y16384', 'z50000', 'z16384', 'w20000'])
        ->and($counts)->toBe([16_384, 16_384, 32_768])
        ->and($hidden)->toBeFalse()
        ->and($delivered)->toBe($counted);
})->with(Backends::runners());

it('owes nothing after a writeSome that counted all it handed, however long the offer, so a write of other bytes goes through', function (): void {
    [[$first, $refused, $received]] = Virtual::run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$a, $b] = Loopback::pair(1_048_576);
        $bytes = str_repeat('a', 4_194_304);
        $first = $a->writeSome($bytes, timeout: 0);
        $refused = null;

        try {
            $a->write('other', timeout: 0);
        } catch (InvalidOption $refusal) {
            $refused = $refusal->option;
        }

        return [$first, $refused, Sockets::receive($b, $first + ($refused === null ? 5 : 0))];
    }));

    expect($first)->toBe(262_144)
        ->and($refused)->toBeNull()
        ->and($received)->toBe(str_repeat('a', 262_144) . 'other');
});

it('returns the count of the owed bytes when the write after them in the same call finds the connection lost, owes nothing, and reports the loss at the next call', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$near, $far] = Pairs::sockets();
        $via = new ScriptedOperations(new StreamOperations(), []);
        $socket = new Socket($via, $near, 'near', 'far');
        $client = new Connection($socket);
        $script = [4, 4, 'lost'];
        $via->writing = static function (Socket $socket) use (&$script): int {
            $step = array_shift($script);

            if ($step === 'lost') {
                $socket->gone = true;

                throw new ConnectionLost('far');
            }

            return (int) $step;
        };
        $counts = [$client->writeSome('abcdefgh', timeout: 0)];
        $owedBefore = $socket->owed;
        $counts[] = $client->writeSome('efghijkl', timeout: 0);
        $owedAfter = $socket->owed;
        $after = [];

        foreach ([static fn(): int => $client->writeSome('ijkl', timeout: 0), static fn(): null => $client->write('ijkl', timeout: 0)] as $call) {
            try {
                $call();
                $after[] = 'returned';
            } catch (ConnectionLost $lost) {
                $after[] = $lost::class;
            }
        }

        $client->close();
        fclose($far);

        return [$counts, $owedBefore, $owedAfter, $after, $script];
    });

    expect($seen)->toBe([[4, 4], 'efgh', '', [ConnectionLost::class, ConnectionLost::class], []]);
})->with(Backends::runners());
