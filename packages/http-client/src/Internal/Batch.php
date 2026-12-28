<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Generator;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Responses;
use Throwable;

/**
 * @internal
 */
final class Batch
{
    private const int PRODUCER_BUDGET = 1_000_000;

    /** @var array<array-key, ResponseInterface> */
    private array $responses = [];

    /** @var array<array-key, ClientExceptionInterface> */
    private array $failures = [];

    /** @var array<array-key, true> */
    private array $keys = [];

    private int $unfinished = 0;

    private int $most = -1;

    private bool $broken = false;

    private int $producing = 0;

    private readonly Condition $finished;

    private function __construct(private readonly ClientInterface $client, private readonly int $limit)
    {
        $this->finished = new Condition();
    }

    /** @param iterable<mixed, mixed> $requests */
    public static function send(ClientInterface $client, iterable $requests, int $limit): Responses
    {
        if ($limit < 1 || $limit > 512) {
            throw new InvalidOption('limit', sprintf('must be from 1 to 512; got %d. Pass how many requests may be in flight at once, such as 10', $limit));
        }

        return Runner::run(static fn(): Responses => new self($client, $limit)->drive($requests), 'requests', "is an iterable whose code suspends its Fiber outside psr-components/async, such as a generator that calls Fiber::suspend(), so Client::concurrently() can't pull from it. Make that code wait through psr-components/async (Task::sleep(), Io or a Condition), or pass the requests as an array");
    }

    private static function refusal(string $client): InvalidOption
    {
        return new InvalidOption('client', sprintf("is %s, which suspends Fibers itself, so Client::concurrently() can't drive it. Send its requests with sendRequest() one at a time, or use its own concurrency API", $client));
    }

    /** @param iterable<mixed, mixed> $requests */
    private function drive(iterable $requests): Responses
    {
        try {
            $held = Scope::open(fn(Scope $scope): ?Throwable => $this->pull($scope, $requests));
        } catch (ForeignSuspension) {
            throw self::refusal(get_debug_type($this->client));
        }

        if ($held instanceof Throwable) {
            throw $held;
        }

        $responses = [];
        $failures = [];

        foreach (array_keys($this->keys) as $key) {
            if (isset($this->responses[$key])) {
                $responses[$key] = $this->responses[$key];
            } else {
                $failures[$key] = $this->failures[$key];
            }
        }

        return new Responses($responses, $failures);
    }

    /** @param iterable<mixed, mixed> $requests */
    private function pull(Scope $scope, iterable $requests): ?Throwable
    {
        $timed = !is_array($requests);
        $source = (static fn(): Generator => yield from $requests)();
        $held = null;

        try {
            $began = $timed ? hrtime(true) : 0;

            for ($source->current(); $source->valid(); $source->next()) {
                if ($timed) {
                    $this->producing += hrtime(true) - $began;
                }

                $key = self::key($source->key());
                $request = $source->current();
                $this->check($key, $request);
                $this->start($scope, $key, $request);
                $this->await($this->limit - 1);

                if ($this->producing > self::PRODUCER_BUDGET && !$this->broken && $this->unfinished > 0) {
                    $this->producing = 0;
                    Task::pass();
                }

                if ($this->broken) {
                    break;
                }

                $began = $timed ? hrtime(true) : 0;
            }
        } catch (Cancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $error) {
            $held = $error;
        }

        $this->await(0);

        return $held;
    }

    private function await(int $most): void
    {
        while ($this->unfinished > $most) {
            $this->most = $most;
            $this->finished->wait();
            $this->producing = 0;
        }
    }

    private static function key(mixed $key): int|string
    {
        return is_int($key) || is_string($key) ? $key : throw new InvalidOption('requests', sprintf('must use integer or string keys; got a %s key. Key each request by an integer or a string', get_debug_type($key)));
    }

    /** @phpstan-assert RequestInterface $request */
    private function check(int|string $key, mixed $request): void
    {
        if (!$request instanceof RequestInterface) {
            throw new InvalidOption('requests', sprintf('must hold only requests; item %s is %s. Pass an iterable of RequestInterface objects', $key, get_debug_type($request)));
        }

        if (isset($this->keys[$key])) {
            throw new InvalidOption('requests', sprintf('has the key %s twice. Give each request its own key', $key));
        }

        $this->keys[$key] = true;
    }

    private function start(Scope $scope, int|string $key, RequestInterface $request): void
    {
        ++$this->unfinished;

        try {
            $scope->spawn(function () use ($key, $request): void {
                try {
                    $this->responses[$key] = $this->client->sendRequest($request);
                } catch (ClientExceptionInterface $failure) {
                    $this->failures[$key] = $failure;
                } finally {
                    if (!isset($this->responses[$key]) && !isset($this->failures[$key])) {
                        $this->broken = true;
                    }

                    if (--$this->unfinished <= $this->most) {
                        $this->most = -1;
                        $this->finished->wake();
                    }
                }
            }, eager: true);
        } catch (Throwable $refused) {
            --$this->unfinished;

            throw $refused;
        }
    }
}
