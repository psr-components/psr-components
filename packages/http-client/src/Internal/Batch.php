<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Fiber;
use Generator;
use LogicException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Internal\Io\ForeignSuspension;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Responses;
use Throwable;
use WeakMap;

/**
 * @internal
 */
final class Batch
{
    /** @var array<array-key, ResponseInterface> */
    private array $responses = [];

    /** @var array<array-key, ClientExceptionInterface> */
    private array $failures = [];

    /** @var array<array-key, true> */
    private array $keys = [];

    /**
     * @var array<int, Fiber>
     * @psalm-var array<int, Fiber>
     * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
     */
    private array $inFlight = [];

    private ?Throwable $stop = null;

    /**
     * @psalm-var WeakMap<Fiber, string>|null
     * @phpstan-var WeakMap<Fiber<mixed, mixed, mixed, mixed>, string>|null
     */
    private static ?WeakMap $clients = null;

    private function __construct(private readonly ClientInterface $client, private readonly Loop $loop, private readonly int $limit) {}

    /** @param iterable<mixed, mixed> $requests */
    public static function send(ClientInterface $client, iterable $requests, int $limit): Responses
    {
        if ($limit < 1 || $limit > 512) {
            throw new InvalidOption('limit', sprintf('must be from 1 to 512; got %d. Pass how many requests may be in flight at once, such as 10', $limit));
        }

        try {
            $active = Loop::active();

            if ($active instanceof Loop && Fiber::getCurrent() instanceof Fiber) {
                return new self($client, $active, $limit)->drive($requests);
            }

            $loop = new Loop();

            return $loop->run(static fn(): Responses => new self($client, $loop, $limit)->drive($requests));
        } catch (ForeignSuspension $suspension) {
            throw self::refusal($suspension);
        }
    }

    public static function refusal(ForeignSuspension $suspension): InvalidOption
    {
        $client = self::clients()[$suspension->fiber] ?? 'a client';

        return new InvalidOption('client', sprintf("is %s, which suspends Fibers itself, so Client::concurrently() can't drive it. Send its requests with sendRequest() one at a time, or use its own concurrency API", $client));
    }

    /**
     * @psalm-return WeakMap<Fiber, string>
     * @phpstan-return WeakMap<Fiber<mixed, mixed, mixed, mixed>, string>
     */
    private static function clients(): WeakMap
    {
        return self::$clients ??= new WeakMap();
    }

    /** @param iterable<mixed, mixed> $requests */
    private function drive(iterable $requests): Responses
    {
        $controller = Fiber::getCurrent() ?? throw new LogicException('A batch runs only inside Loop::run().');
        $pending = null;

        $source = (static fn(): Generator => yield from $requests)();
        $started = false;

        try {
            while (true) {
                while (count($this->inFlight) >= $this->limit && !$this->stop instanceof Throwable) {
                    $this->await();
                }

                if ($this->stop instanceof Throwable) {
                    break;
                }

                $started ? $source->next() : $started = true;

                if (!$source->valid()) {
                    break;
                }

                $key = self::key($source->key());
                $request = $source->current();
                $this->check($key, $request);
                $this->start($controller, $key, $request);
            }
        } catch (Abandoned $abandoned) {
            $this->stop ??= $abandoned;
        } catch (Throwable $error) {
            $pending = $error;
        }

        while ($this->inFlight !== [] && !$this->stop instanceof Throwable) {
            $this->await();
        }

        $stop = $this->stop;

        if ($stop instanceof Throwable) {
            $this->abandon();

            throw $stop;
        }

        if ($pending instanceof Throwable) {
            throw $pending;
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

    /**
     * @psalm-param Fiber $controller
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $controller
     */
    private function start(Fiber $controller, int|string $key, RequestInterface $request): void
    {
        $spawned = $this->loop->spawn(function () use ($controller, $key, $request): void {
            $self = Fiber::getCurrent();

            if ($self instanceof Fiber) {
                self::clients()->offsetSet($self, get_debug_type($this->client));
            }

            try {
                $this->responses[$key] = $this->client->sendRequest($request);
            } catch (ClientExceptionInterface $failure) {
                $this->failures[$key] = $failure;
            } catch (Throwable $error) {
                $this->stop ??= $error;
            } finally {
                $self = Fiber::getCurrent();

                if ($self instanceof Fiber) {
                    unset($this->inFlight[spl_object_id($self)], self::clients()[$self]);
                }

                $this->loop->wake($controller);
            }
        });

        if (!$spawned->done) {
            $this->inFlight[spl_object_id($spawned->fiber)] = $spawned->fiber;
        }
    }

    private function await(): void
    {
        try {
            $this->loop->park();
        } catch (Abandoned $abandoned) {
            $this->stop ??= $abandoned;
        }
    }

    private function abandon(): void
    {
        foreach ($this->inFlight as $fiber) {
            $this->loop->cancel($fiber);

            $fiber->throw(new Abandoned('The batch stopped.'));

            if (!$fiber->isTerminated()) {
                $this->loop->cancel($fiber);
            }
        }

        $this->inFlight = [];
    }
}
