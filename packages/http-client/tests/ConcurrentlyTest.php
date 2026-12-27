<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\FiberLimit;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\BatchFailed;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Internal\Batch;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Responses;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

afterEach(fn() => TestServer::stopAll());

function at(string $path): Request
{
    return new Request('GET', 'https://api.example.com' . $path);
}

function answering(): FakeClient
{
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/fail*', fn() => throw new NetworkError(at('/fail'), NetworkFailure::Connect, false, 'the connection was refused'));
    $fake->respond('*', fn(RequestInterface $request): Response => new Response(200, [], $request->getUri()->getPath()));

    return $fake;
}

function waitedOk(int $micros): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")->delayed($micros);
}

it('returns every response keyed and ordered like the requests', function (): void {
    $responses = Client::concurrently(answering(), ['b' => at('/b'), 'a' => at('/a'), 7 => at('/seven')]);

    expect(array_keys($responses->responses))->toBe(['b', 'a', 7])
        ->and(array_map(fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses))->toBe(['b' => '/b', 'a' => '/a', 7 => '/seven'])
        ->and($responses->failures)->toBe([]);
});

it('records a failed request without stopping the others', function (): void {
    $responses = Client::concurrently(answering(), ['ok' => at('/ok'), 'bad' => at('/fail'), 'fine' => at('/fine')]);

    expect(array_keys($responses->responses))->toBe(['ok', 'fine'])
        ->and(array_keys($responses->failures))->toBe(['bad'])
        ->and($responses->failures['bad'])->toBeInstanceOf(NetworkError::class);
});

it('throws BatchFailed when any request failed', function (): void {
    $one = Client::concurrently(answering(), ['ok' => at('/ok'), 'a' => at('/fail'), 'c' => at('/c')]);
    $two = Client::concurrently(answering(), ['a' => at('/fail'), 'b' => at('/fail-too'), 'c' => at('/c')]);

    expect(fn() => $one->throwIfAnyFailed())->toThrow(BatchFailed::class, '1 of 3 requests failed: a: GET https://api.example.com/fail failed: the connection was refused')
        ->and(fn() => $two->throwIfAnyFailed())->toThrow(BatchFailed::class, ', and 1 more. Read BatchFailed::$failures for each one.');

    try {
        $two->throwIfAnyFailed();
    } catch (BatchFailed $failed) {
        expect(array_keys($failed->failures))->toBe(['a', 'b'])
            ->and($failed->getPrevious())->toBe($two->failures['a']);
    }
});

it('does nothing when no request failed', function (): void {
    $responses = Client::concurrently(answering(), [at('/a')]);
    $responses->throwIfAnyFailed();

    expect($responses->responses)->toHaveCount(1);
});

it('returns an empty collection for no requests', function (): void {
    $responses = Client::concurrently(answering(), []);

    expect($responses->responses)->toBe([])->and($responses->failures)->toBe([]);
});

it('never holds more requests pulled and unfinished than the limit', function (): void {
    $pulled = 0;
    $finished = 0;
    $most = 0;
    $requests = (function () use (&$pulled, &$finished, &$most): Generator {
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            ++$pulled;
            $most = max($most, $pulled - $finished);

            yield $name => at('/' . $name);
        }
    })();
    $fake = new FakeClient();
    $fake->respond('*', function () use (&$finished): Response {
        ++$finished;

        return new Response(200);
    });
    $responses = Client::concurrently($fake, $requests, limit: 2);

    expect($most)->toBeLessThanOrEqual(2)->and(array_keys($responses->responses))->toBe(['a', 'b', 'c', 'd', 'e']);
});

it('sends a request as it is pulled', function (): void {
    $log = [];
    $requests = (function () use (&$log): Generator {
        foreach (['a', 'b', 'c'] as $name) {
            $log[] = 'yield ' . $name;

            yield $name => at('/' . $name);
        }
    })();
    $fake = new FakeClient();
    $fake->respond('*', function (RequestInterface $request) use (&$log): Response {
        $log[] = 'send ' . $request->getUri()->getPath();

        return new Response(200);
    });
    Client::concurrently($fake, $requests, limit: 2);

    expect($log)->toBe(['yield a', 'send /a', 'yield b', 'send /b', 'yield c', 'send /c']);
});

it('writes a request on an idle connection before it pulls the next', function (): void {
    $server = TestServer::start([[waitedOk(0), waitedOk(0)], [waitedOk(0)]]);
    $client = new Client(timeout: 5);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));
    $received = null;
    $requests = (function () use ($server, &$received): Generator {
        yield 'first' => new Request('GET', $server->uri('/first'));
        $received = count($server->received());

        yield 'second' => new Request('GET', $server->uri('/second'));
    })();
    $responses = Client::concurrently($client, $requests, limit: 2);

    expect($received)->toBe(2)->and(array_keys($responses->responses))->toBe(['first', 'second']);
});

it('takes each response inside the start of its request when the client never waits, so the batch never waits', function (): void {
    [$responses, $turns] = Tasks::counted(static fn(): Responses => Client::concurrently(answering(), ['a' => at('/a'), 'b' => at('/b'), 'c' => at('/c')], 2));

    expect(array_keys($responses->responses))->toBe(['a', 'b', 'c'])->and($turns)->toBe(0);
});

it('records a request that fails inside its start and sends the next one as it is pulled', function (): void {
    $log = [];
    $requests = (function () use (&$log): Generator {
        foreach (['a', 'fail', 'c'] as $name) {
            $log[] = 'yield ' . $name;

            yield $name => at('/' . $name);
        }
    })();
    $fake = new FakeClient();
    $fake->respond('*', function (RequestInterface $request) use (&$log): Response {
        $log[] = 'send ' . $request->getUri()->getPath();

        if ($request->getUri()->getPath() === '/fail') {
            throw new NetworkError($request, NetworkFailure::Connect, false, 'the connection was refused');
        }

        return new Response(200);
    });
    $responses = Client::concurrently($fake, $requests, limit: 2);

    expect($log)->toBe(['yield a', 'send /a', 'yield fail', 'send /fail', 'yield c', 'send /c'])
        ->and(array_keys($responses->responses))->toBe(['a', 'c'])
        ->and(array_keys($responses->failures))->toBe(['fail']);
});

it('pulls nothing more once a request throws an exception that is not a client exception inside its start', function (string $broken, array $pulled): void {
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/' . $broken, fn() => throw new LogicException('a bug in a listener'));
    $fake->respond('*', fn(): Response => new Response(200));
    $log = new ArrayObject();
    $requests = (static function () use ($log): Generator {
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $name) {
            $log[] = $name;

            yield $name => at('/' . $name);
        }
    })();

    expect(fn() => Client::concurrently($fake, $requests, limit: 10))->toThrow(LogicException::class, 'a bug in a listener')
        ->and($log->getArrayCopy())->toBe($pulled)
        ->and(array_map(static fn(RequestInterface $request): string => $request->getUri()->getPath(), $fake->sent()))->toBe(array_map(static fn(string $name): string => '/' . $name, $pulled));
})->with([
    'in the first request' => ['a', ['a']],
    'in a later request' => ['c', ['a', 'b', 'c']],
]);

it('waits for a free slot before pulling the next request', function (): void {
    $server = TestServer::start([[waitedOk(150_000)], [waitedOk(150_000)], [waitedOk(150_000)]]);
    $log = [];
    $start = hrtime(true);
    $requests = (function () use (&$log, $server, $start): Generator {
        foreach (['a', 'b', 'c'] as $name) {
            $log[$name] = (float) (hrtime(true) - $start) / 1e9;

            yield $name => new Request('GET', $server->uri('/' . $name));
        }
    })();
    $responses = Client::concurrently(new Client(), $requests, limit: 2);

    expect($responses->responses)->toHaveCount(3)
        ->and($log['b'])->toBeLessThan(0.1)
        ->and($log['c'])->toBeGreaterThanOrEqual(0.15);
});

it('lets the requests in flight finish before a failing generator throws', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));
    $requests = (function (): Generator {
        yield 'a' => at('/a');
        yield 'b' => at('/b');

        throw new RuntimeException('the source of requests broke');
    })();

    expect(fn() => Client::concurrently($fake, $requests))->toThrow(RuntimeException::class, 'the source of requests broke')
        ->and(count($fake->sent()))->toBe(2);
});

it('rejects requests it cannot send', function (iterable $requests, string $message): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));

    expect(fn() => Client::concurrently($fake, $requests))->toThrow(InvalidOption::class, $message)
        ->and(count($fake->sent()))->toBe(1);
})->with([
    'not a request' => [fn(): array => ['a' => at('/a'), 'x' => 'GET /x'], 'The requests option must hold only requests; item x is string. Pass an iterable of RequestInterface objects.'],
    'a key twice' => [fn(): Generator => (function (): Generator {
        yield 'a' => at('/a');
        yield 'a' => at('/again');
    })(), 'The requests option has the key a twice. Give each request its own key.'],
]);

it('rejects a limit out of range', function (int $limit): void {
    expect(fn() => Client::concurrently(answering(), [], limit: $limit))
        ->toThrow(InvalidOption::class, sprintf('The limit option must be from 1 to 512; got %d. Pass how many requests may be in flight at once, such as 10.', $limit));
})->with([0, 513]);

it('stops the batch on an exception that is not a client exception', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', fn() => throw new LogicException('a bug in a listener'));

    expect(fn() => Client::concurrently($fake, [at('/a'), at('/b')]))->toThrow(LogicException::class, 'a bug in a listener')
        ->and(count($fake->sent()))->toBe(1);
});

it('closes the connections of requests it abandons', function (): void {
    $server = TestServer::start([[waitedOk(1_000_000)], [waitedOk(0)], [waitedOk(0)]]);
    $client = new Client();
    $stack = new class ($client) implements ClientInterface {
        public function __construct(private readonly ClientInterface $client) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $response = $this->client->sendRequest($request);

            if ($request->getUri()->getPath() === '/broken') {
                throw new LogicException('a bug after the response');
            }

            return $response;
        }
    };
    $start = hrtime(true);

    expect(fn() => Client::concurrently($stack, ['slow' => new Request('GET', $server->uri('/slow')), 'broken' => new Request('GET', $server->uri('/broken'))]))
        ->toThrow(LogicException::class, 'a bug after the response')
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.5)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/after')))->getBody())->toBe('ok')
        ->and(count($server->connections()))->toBe(3);
});

it('refuses a client that suspends Fibers itself', function (): void {
    $client = new class implements ClientInterface {
        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            Fiber::suspend();

            return new Response(200);
        }
    };

    expect(fn() => Client::concurrently($client, [at('/a')]))->toThrow(InvalidOption::class, 'which suspends Fibers itself, so Client::concurrently() can\'t drive it');
});

it('runs a batch inside a batch', function (): void {
    $inner = answering();
    $outer = new FakeClient();
    $outer->respond('*', fn(RequestInterface $request): Response => new Response(200, [], (string) count(Client::concurrently($inner, [at('/x'), at('/y')])->responses)));
    $responses = Client::concurrently($outer, [at('/a'), at('/b')]);

    expect(array_map(fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses))->toBe(['2', '2']);
});

it('runs a batch of real requests inside a batch', function (): void {
    $server = TestServer::start([[waitedOk(100_000)], [waitedOk(100_000)], [waitedOk(100_000)], [waitedOk(100_000)]]);
    $client = new Client();
    $outer = new FakeClient();
    $outer->respond('*', fn(): Response => new Response(200, [], (string) count(Client::concurrently($client, [new Request('GET', $server->uri('/x')), new Request('GET', $server->uri('/y'))])->responses)));
    $start = hrtime(true);
    $responses = Client::concurrently($outer, [at('/a'), at('/b')]);

    expect(array_map(fn(ResponseInterface $response): string => (string) $response->getBody(), $responses->responses))->toBe(['2', '2'])
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.3);
});

it('overlaps real requests', function (int $limit, float $atLeast, float $under): void {
    $server = TestServer::start([[waitedOk(200_000)], [waitedOk(200_000)], [waitedOk(200_000)]]);
    $start = hrtime(true);
    $responses = Client::concurrently(new Client(), array_fill(0, 3, new Request('GET', $server->uri())), limit: $limit);
    $elapsed = (float) (hrtime(true) - $start) / 1e9;

    expect($responses->responses)->toHaveCount(3)
        ->and($elapsed)->toBeGreaterThanOrEqual($atLeast)->toBeLessThan($under);
})->with([
    'all at once' => [10, 0.2, 0.45],
    'one at a time' => [1, 0.6, 2.0],
]);

it('sends through a client that blocks, one request at a time', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', fn(RequestInterface $request): Response => new Response(200, [], $request->getUri()->getPath()));
    $responses = Client::concurrently($fake, [at('/1'), at('/2'), at('/3')]);

    expect(array_map(fn(RequestInterface $request): string => $request->getUri()->getPath(), $fake->sent()))->toBe(['/1', '/2', '/3'])
        ->and($responses)->toBeInstanceOf(Responses::class);
});

it('abandons a batch inside a batch that stops', function (): void {
    $server = TestServer::start([[waitedOk(1_000_000)], [waitedOk(1_000_000)], [waitedOk(0)]]);
    $client = new Client();
    $outer = new FakeClient();
    $outer->respond('GET https://api.example.com/inner', fn(): Response => new Response(200, [], (string) count(Client::concurrently($client, [new Request('GET', $server->uri('/x')), new Request('GET', $server->uri('/y'))])->responses)));
    $outer->respond('GET https://api.example.com/broken', function (): never {
        Task::sleep(0.05);

        throw new LogicException('a bug in the outer batch');
    });
    $start = hrtime(true);

    expect(fn() => Client::concurrently($outer, [at('/inner'), at('/broken')]))->toThrow(LogicException::class, 'a bug in the outer batch')
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.5)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/after')))->getBody())->toBe('ok');
});

it('stops a nested batch with the exception of the request that broke', function (): void {
    $fake = new FakeClient();
    $calls = [];
    $fake->respond('*', function (RequestInterface $request) use (&$calls): Response {
        $path = $request->getUri()->getPath();
        $calls[$path] = ($calls[$path] ?? 0) + 1;

        if ($path === '/a' && $calls[$path] === 2) {
            throw new LogicException('a bug on the retry of a');
        }

        return new Response(503);
    });
    $inner = new PsrComponents\Http\Client\RetryingClient($fake, retries: 5, clock: new PsrComponents\Clock\Testing\FakeClock());
    $outer = new FakeClient();
    $outer->respond('*', function () use ($inner): Response {
        Client::concurrently($inner, ['a' => at('/a'), 'c' => at('/c')]);

        return new Response(200);
    });

    expect(fn() => Client::concurrently($outer, ['outer' => at('/outer')]))->toThrow(LogicException::class, 'a bug on the retry of a');
});

it('lets a generator send its own request while the batch holds the connection', function (): void {
    $pages = TestServer::start([[waitedOk(300_000), waitedOk(0)]]);
    $items = TestServer::start([[waitedOk(50_000), waitedOk(0)]]);
    $client = new Client(timeout: 5, connectionsPerOrigin: 1);
    $start = hrtime(true);
    $waited = 0.0;
    $requests = (function () use ($client, $pages, $items, $start, &$waited): Generator {
        yield 'slow' => new Request('GET', $pages->uri('/slow'));
        yield 'other' => new Request('GET', $items->uri('/other'));
        Task::sleep(0.05);
        $client->sendRequest(new Request('GET', $pages->uri('/page')));
        $waited = (float) (hrtime(true) - $start) / 1e9;

        yield 'fromPage' => new Request('GET', $items->uri('/from-page'));
    })();
    $responses = Client::concurrently($client, $requests, limit: 5);

    expect(array_keys($responses->responses))->toBe(['slow', 'other', 'fromPage'])
        ->and($waited)->toBeGreaterThanOrEqual(0.3)
        ->and(array_map(count(...), $pages->connections()))->toBe([2]);
});

it('frees the connections of a batch it refuses for a client that suspends Fibers itself', function (): void {
    $slow = TestServer::start([[waitedOk(500_000)], [waitedOk(0)]]);
    $fast = TestServer::start([[waitedOk(50_000)]]);
    $client = new Client(timeout: 1.5, connectionsPerOrigin: 1);
    $stack = new class ($client) implements ClientInterface {
        public function __construct(private readonly ClientInterface $client) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $response = $this->client->sendRequest($request);

            if ($request->getUri()->getPath() === '/foreign') {
                Fiber::suspend();
            }

            return $response;
        }
    };

    expect(fn() => Client::concurrently($stack, ['slow' => new Request('GET', $slow->uri('/slow')), 'foreign' => new Request('GET', $fast->uri('/foreign'))]))
        ->toThrow(InvalidOption::class, 'suspends Fibers itself');
    $start = hrtime(true);

    expect((string) $client->sendRequest(new Request('GET', $slow->uri('/after')))->getBody())->toBe('ok')
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.5);
});

it('does not resume a request that waits again after its nested batch stopped', function (): void {
    $resumed = false;
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/stubborn', function () use (&$resumed): Response {
        try {
            Task::sleep(1);
        } catch (Throwable) {
            Task::sleep(0.02);
            $resumed = true;
        }

        return new Response(200);
    });
    $fake->respond('GET https://api.example.com/broken', function (): never {
        Task::sleep(0.01);

        throw new LogicException('a bug in the inner batch');
    });
    $outer = new FakeClient();
    $outer->respond('*', function () use ($fake): Response {
        try {
            Client::concurrently($fake, [at('/stubborn'), at('/broken')]);
        } catch (LogicException) {
        }

        Task::sleep(0.1);

        return new Response(200);
    });
    Client::concurrently($outer, [at('/outer')]);

    expect($resumed)->toBeFalse();
});

it('abandons a nested batch whose generator is waiting when the outer batch stops', function (): void {
    $slow = TestServer::start([[waitedOk(1_000_000)], [waitedOk(0)]]);
    $client = new Client(timeout: 1.5, connectionsPerOrigin: 1);
    $outer = new FakeClient();
    $outer->respond('GET https://api.example.com/nested', function () use ($client, $slow): Response {
        $requests = (function () use ($slow): Generator {
            yield 'slow' => new Request('GET', $slow->uri('/slow'));
            Task::sleep(0.5);

            yield 'later' => new Request('GET', $slow->uri('/later'));
        })();

        return new Response(200, [], (string) count(Client::concurrently($client, $requests)->responses));
    });
    $outer->respond('GET https://api.example.com/broken', function (): never {
        Task::sleep(0.05);

        throw new LogicException('a bug in the outer batch');
    });

    expect(fn() => Client::concurrently($outer, [at('/nested'), at('/broken')]))->toThrow(LogicException::class, 'a bug in the outer batch');
    $start = hrtime(true);

    expect((string) $client->sendRequest(new Request('GET', $slow->uri('/after')))->getBody())->toBe('ok')
        ->and((float) (hrtime(true) - $start) / 1e9)->toBeLessThan(0.5);
});

it('refuses a client that suspends Fibers itself in a batch inside a redirect policy', function (): void {
    $foreign = new class implements ClientInterface {
        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            Task::sleep(0.01);
            Fiber::suspend();

            return new Response(200);
        }
    };
    $target = TestServer::start([[waitedOk(0)], [waitedOk(0)]]);
    $redirecting = TestServer::start([[Reply::with("HTTP/1.1 302 Found\r\nLocation: {$target->uri('/next')}\r\nContent-Length: 0\r\n\r\n")], [waitedOk(0)]]);
    $client = new Client(redirectPolicy: fn(): bool => Client::concurrently($foreign, [at('/a')])->failures === []);

    expect(fn() => $client->sendRequest(new Request('GET', $redirecting->uri())))
        ->toThrow(InvalidOption::class, 'which suspends Fibers itself, so Client::concurrently() can\'t drive it')
        ->and((string) $client->sendRequest(new Request('GET', $redirecting->uri('/plain')))->getBody())->toBe('ok');
});

it('refuses a generator of requests that suspends its Fiber itself, naming the requests argument', function (): void {
    $requests = (static function (): Generator {
        Fiber::suspend();

        yield at('/a');
    })();

    expect(static fn(): Responses => Client::concurrently(answering(), $requests))
        ->toThrow(InvalidOption::class, "The requests option is an iterable whose code suspends its Fiber outside psr-components/async, such as a generator that calls Fiber::suspend(), so Client::concurrently() can't pull from it. Make that code wait through psr-components/async (Task::sleep(), Io or a Condition), or pass the requests as an array.");
});

it('sends no request a batch pulls after it was cancelled', function (): void {
    $sent = new ArrayObject();
    $client = new class ($sent) implements ClientInterface {
        /** @param ArrayObject<int, string> $sent */
        public function __construct(private readonly ArrayObject $sent) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->sent[] = $request->getUri()->getPath();

            return new Response();
        }
    };
    $requests = (static function (): Generator {
        yield 'one' => at('/one');

        try {
            Task::sleep(10);
        } catch (Cancelled) {
        }

        yield 'two' => at('/two');
    })();
    $thrown = Tasks::run(static function () use ($client, $requests): ?Throwable {
        $batch = Tasks::spawn(static fn(): Responses => Batch::send($client, $requests, 2));
        Task::pass();
        Task::pass();
        $batch->cancel();

        try {
            $batch->await();
        } catch (Throwable $thrown) {
            return $thrown;
        }

        return null;
    });

    expect($sent->getArrayCopy())->toBe(['/one'])->and($thrown)->toBeInstanceOf(Cancelled::class);
});

it('wakes a batch waiting for its last requests once, when the last one finishes', function (): void {
    $parked = [];
    Batch::send(new class ($parked) implements ClientInterface {
        /** @param list<bool> $parked */
        public function __construct(private array &$parked) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            Task::pass();

            foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
                $batch = $frame['object'] ?? null;

                if ($batch instanceof Batch) {
                    $finished = new ReflectionProperty(Batch::class, 'finished')->getValue($batch);
                    $this->parked[] = $finished instanceof Condition && !$finished->waiters->isEmpty();
                }
            }

            return new Response();
        }
    }, [at('/one'), at('/two'), at('/three')], 5);

    expect($parked)->toBe([true, true, true]);
});

function fiberCap(int $more): string
{
    Loop::drain();
    $alive = new ReflectionProperty(Loop::class, 'alive')->getValue();
    $path = (string) tempnam(sys_get_temp_dir(), 'psr-http-fibers-');
    file_put_contents($path, (string) intdiv(((is_int($alive) ? $alive : 0) + $more) * 16 + 6, 7));
    Loop::probe($path, 1);

    return $path;
}

function sleepingClient(): ClientInterface
{
    return new class implements ClientInterface {
        public int $started = 0;

        public int $finished = 0;

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            ++$this->started;
            Task::sleep(0.01);
            ++$this->finished;

            return new Response();
        }
    };
}

/** @return array<string, Request> */
function manyRequests(int $count): array
{
    $requests = [];

    for ($i = 0; $i < $count; ++$i) {
        $requests["r{$i}"] = at("/{$i}");
    }

    return $requests;
}

it('throws FiberLimit from a batch that reaches the Fiber limit, once the requests it started have finished', function (): void {
    $client = sleepingClient();
    $path = fiberCap(6);

    try {
        $thrown = null;

        try {
            Client::concurrently($client, manyRequests(30), 30);
        } catch (Throwable $caught) {
            $thrown = $caught;
        }
    } finally {
        Loop::probe();
        unlink($path);
    }

    expect($thrown)->toBeInstanceOf(FiberLimit::class)
        ->and($client->started)->toBeGreaterThan(0)->toBeLessThan(30)
        ->and($client->finished)->toBe($client->started);
});

it('sends more requests at once than the Fiber limit allows when none of them waits, each giving its Fiber to the next', function (): void {
    $path = fiberCap(2);

    try {
        $responses = Client::concurrently(answering(), manyRequests(30), 30);
    } finally {
        Loop::probe();
        unlink($path);
    }

    expect($responses->responses)->toHaveCount(30)->and($responses->failures)->toBe([]);
});

it('throws FiberLimit to a caller in a task from a batch that reaches the Fiber limit while a sibling task runs on', function (): void {
    $client = sleepingClient();
    $path = fiberCap(8);

    try {
        [$thrown, $siblingRunning] = Tasks::run(static function () use ($client): array {
            $sibling = Tasks::spawn(static function (): void {
                for ($i = 0; $i < 300; ++$i) {
                    Task::sleep(0.01);
                }
            });
            $thrown = null;

            try {
                Client::concurrently($client, manyRequests(30), 30);
            } catch (Throwable $caught) {
                $thrown = $caught;
            }

            return [$thrown, !$sibling->done];
        });
    } finally {
        Loop::probe();
        unlink($path);
    }

    expect($thrown)->toBeInstanceOf(FiberLimit::class)
        ->and($siblingRunning)->toBeTrue()
        ->and($client->finished)->toBe($client->started);
});
