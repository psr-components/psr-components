<?php

declare(strict_types=1);

use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\AltSvc\Registry;
use PsrComponents\Http\Client\Internal\Batch;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Pool;
use PsrComponents\Http\Client\Responses;
use PsrComponents\Http\Client\RetryingClient;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Client\Tests\Fixtures\WaitingStream;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Pair;
use PsrComponents\Http\Client\Tests\Support\RecordingCache;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\Uri;

afterEach(function (): void {
    TestServer::stopAll();
    H3Server::stopAll();
});

function cancelledAfter(float $seconds, Closure $work): ?Throwable
{
    return Scope::open(static function (Scope $scope) use ($seconds, $work): ?Throwable {
        $thrown = null;
        $task = $scope->spawn(static function () use ($work, &$thrown): void {
            try {
                $work();
            } catch (Throwable $caught) {
                $thrown = $caught;

                if ($caught instanceof Cancelled) {
                    throw $caught;
                }
            }
        });
        Task::sleep($seconds);
        $task->cancel();
        Task::pass();

        return $thrown;
    });
}

function openSockets(): int
{
    return count(array_filter(get_resources('stream'), static fn($stream): bool => in_array(stream_get_meta_data($stream)['stream_type'], ['tcp_socket/ssl', 'tcp_socket', 'udp_socket'], true)));
}

/** @return array<string, array<array-key, mixed>> */
function poolHolds(Client $client): array
{
    $pool = (fn(): Pool => $this->pool)->call($client);

    return (fn(): array => array_filter(['idle' => $this->idle, 'shared' => $this->shared, 'open' => $this->open, 'pending' => $this->pending, 'waiting' => $this->waiting, 'handed' => $this->handed]))->call($pool);
}

it('throws Cancelled, closes the connection and frees its slot when a request is cancelled mid-response', function (): void {
    $ok = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok";
    $server = TestServer::start([[Reply::with($ok)->delayed(1_000_000)], [Reply::with($ok)]]);
    $client = new Client(connectionsPerOrigin: 1);
    $thrown = cancelledAfter(0.1, static fn() => $client->sendRequest(new Request('GET', $server->uri('/slow'))));
    $start = hrtime(true);
    $after = (string) $client->sendRequest(new Request('GET', $server->uri('/after')))->getBody();

    expect($thrown)->toBeInstanceOf(Cancelled::class)
        ->and($after)->toBe('ok')
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.5)
        ->and(count($server->connections()))->toBe(2);
});

it('throws Cancelled, not RequestError, when the request is cancelled while its body is being read', function (): void {
    $server = TestServer::start([[Reply::silent()]]);
    $client = new Client();
    $body = new WaitingStream(new HttpFactory()->createStream('payload'), 1.0);
    $thrown = cancelledAfter(0.05, static fn() => $client->sendRequest(new Request('POST', $server->uri('/upload'), [], $body)));

    expect($thrown)->toBeInstanceOf(Cancelled::class);
});

it('throws Cancelled, not a malformed response, when the request is cancelled while its response is being stored', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")]]);
    $streams = new class implements StreamFactoryInterface {
        #[Override]
        public function createStream(string $content = ''): StreamInterface
        {
            return new HttpFactory()->createStream($content);
        }

        #[Override]
        public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
        {
            return new WaitingStream(new HttpFactory()->createStreamFromFile($filename, $mode), 1.0);
        }

        #[Override]
        public function createStreamFromResource($resource): StreamInterface
        {
            return new HttpFactory()->createStreamFromResource($resource);
        }
    };
    $client = new Client(streamFactory: $streams);
    $thrown = cancelledAfter(0.05, static fn() => $client->sendRequest(new Request('GET', $server->uri())));

    expect($thrown)->toBeInstanceOf(Cancelled::class);
});

it('throws Cancelled, not the last response, when a retry is cancelled while it rewinds the body', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(503));
    $body = new class (new HttpFactory()->createStream('payload')) implements StreamInterface {
        public function __construct(private readonly StreamInterface $inner) {}

        #[Override]
        public function __toString(): string
        {
            return (string) $this->inner;
        }

        #[Override]
        public function close(): void
        {
            $this->inner->close();
        }

        #[Override]
        public function detach()
        {
            return $this->inner->detach();
        }

        #[Override]
        public function getSize(): ?int
        {
            return $this->inner->getSize();
        }

        #[Override]
        public function tell(): int
        {
            return $this->inner->tell();
        }

        #[Override]
        public function eof(): bool
        {
            return $this->inner->eof();
        }

        #[Override]
        public function isSeekable(): bool
        {
            return true;
        }

        #[Override]
        public function seek(int $offset, int $whence = SEEK_SET): void
        {
            $this->inner->seek($offset, $whence);
        }

        #[Override]
        public function rewind(): void
        {
            Task::sleep(1.0);
            $this->inner->rewind();
        }

        #[Override]
        public function isWritable(): bool
        {
            return false;
        }

        #[Override]
        public function write(string $string): int
        {
            return $this->inner->write($string);
        }

        #[Override]
        public function isReadable(): bool
        {
            return true;
        }

        #[Override]
        public function read(int $length): string
        {
            return $this->inner->read($length);
        }

        #[Override]
        public function getContents(): string
        {
            return $this->inner->getContents();
        }

        #[Override]
        public function getMetadata(?string $key = null)
        {
            return $this->inner->getMetadata($key);
        }
    };
    $client = new RetryingClient($fake, retries: 1);
    $thrown = cancelledAfter(0.05, static fn() => $client->sendRequest(new Request('PUT', 'https://api.example.com/item', [], $body)));

    expect($thrown)->toBeInstanceOf(Cancelled::class)
        ->and(count($fake->sent()))->toBe(1);
});

it('leaves no connection open or held when the caller is cancelled once the connection race has a winner', function (bool $deferred): void {
    $pair = Pair::silent(static fn(int $port): array => [[Reply::silent()]]);
    $cache = new RecordingCache();
    new Registry($cache)->learn(Connector::origin(new Uri($pair->uri())), 'h3=":' . $pair->port() . '"');
    $client = new Client(tls: $pair->tls(), http2: Http2::Off, http3: Http3::Negotiate, altSvc: $cache);
    gc_collect_cycles();
    $before = openSockets();
    $thrown = null;
    $connecting = null;
    $won = new Condition();

    Scope::open(static function (Scope $scope) use ($client, $pair, $cache, $won, $deferred, &$thrown, &$connecting): void {
        $caller = $scope->spawn(static function () use ($client, $pair, &$thrown): void {
            try {
                $client->sendRequest(new Request('GET', $pair->uri('/raced')));
            } catch (Throwable $caught) {
                $thrown = $caught;

                if ($caught instanceof Cancelled) {
                    throw $caught;
                }
            }
        });
        $cancel = static function () use ($client, $caller, &$connecting): void {
            $connecting = isset(poolHolds($client)['pending']);
            $caller->cancel();
        };
        $cache->onSet = $deferred ? $won->wake(...) : $cancel;

        if ($deferred) {
            $scope->spawn(static function () use ($client, $won, $cancel): void {
                $won->wait();

                while (isset(poolHolds($client)['pending'])) {
                    Task::pass();
                }

                $cancel();
            });
        }
    });
    gc_collect_cycles();

    expect($connecting)->toBe(!$deferred)
        ->and($thrown)->toBeInstanceOf(Cancelled::class)
        ->and(poolHolds($client))->toBe([])
        ->and(openSockets())->toBe($before);
})->with([
    'before the race returns its winner' => [false],
    'after the race has returned its winner' => [true],
]);

/** @return array{pending: int, waiting: int, handed: int, streams: int, unaccounted: int} */
function poolSettled(Client $client): array
{
    $pool = (fn(): Pool => $this->pool)->call($client);

    return (fn(): array => [
        'pending' => count($this->pending),
        'waiting' => array_sum(array_map(count(...), $this->waiting)),
        'handed' => count($this->handed),
        'streams' => array_sum($this->streams),
        'unaccounted' => array_sum($this->open) - count($this->idle) - array_sum(array_map(count(...), $this->shared)),
    ])->call($pool);
}

it('cancels a batch whose caller\'s task is cancelled by a sibling, leaving no slot held, nothing pending and no request counted in flight', function (Closure $start, Http2 $http2, int $perOrigin, int $count): void {
    $server = $start();
    $client = new Client(timeout: 5, connectionsPerOrigin: $perOrigin, http2: $http2);
    $requests = [];

    foreach (array_slice(['a', 'b', 'c', 'd', 'e'], 0, $count) as $key) {
        $requests[$key] = new Request('GET', $server->uri("/{$key}"));
    }

    $thrown = cancelledAfter(0.2, static fn(): Responses => Client::concurrently($client, $requests, 4));

    expect($thrown)->toBeInstanceOf(Cancelled::class)
        ->and(poolSettled($client))->toBe(['pending' => 0, 'waiting' => 0, 'handed' => 0, 'streams' => 0, 'unaccounted' => 0])
        ->and(Batch::$inFlight)->toBe(0)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/after')))->getBody())->toBe('after')
        ->and(poolSettled($client))->toBe(['pending' => 0, 'waiting' => 0, 'handed' => 0, 'streams' => 0, 'unaccounted' => 0]);
})->with([
    'HTTP/2, four streams on one connection' => [
        static fn(): TestServer => TestServer::start([[Reply::h2(H2::settings()), Reply::h2(''), Reply::h2(''), Reply::h2(''), Reply::h2(H2::response(9, 200, [], 'after'))->delayed(400_000)]]),
        Http2::PriorKnowledge,
        1,
        4,
    ],
    'HTTP/1.1, two in flight, two waiting for a connection and one not pulled' => [
        static fn(): TestServer => TestServer::start([
            [Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")->delayed(2_000_000)],
            [Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")->delayed(2_000_000)],
            [Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nafter")],
        ]),
        Http2::Off,
        2,
        5,
    ],
]);
