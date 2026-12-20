<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Testing;

use Closure;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Testing\Internal\Assertions;
use PsrComponents\Http\Handlers\Testing\Internal\Pattern;

final class FakeHandler implements RequestHandlerInterface
{
    /** @var list<ServerRequestInterface> */
    private array $handled = [];

    /**
     * @param ResponseInterface|Closure(ServerRequestInterface): ResponseInterface $response
     */
    public function __construct(
        private readonly ResponseInterface|Closure $response,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->handled[] = $request;
        $response = $this->response instanceof Closure ? self::call($this->response, $request) : $this->response;
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $response;
    }

    /** @return list<ServerRequestInterface> */
    public function handled(): array
    {
        return $this->handled;
    }

    public function reset(): void
    {
        $this->handled = [];
    }

    public function assertHandled(Closure|string $match, ?int $times = null): void
    {
        if ($times !== null && $times < 0) {
            throw new InvalidExpectation('times', "The expected number of handled requests must be zero or greater; got {$times}.");
        }

        [$description, $found] = $this->count($match);

        if ($times === null && $found === 0) {
            Assertions::fail("Expected a request matching {$description} to be handled. " . $this->listing());
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected a request matching {$description} to be handled " . ($times === 1 ? '1 time' : "{$times} times") . ', but ' . self::were($found) . '. ' . $this->listing());
        }

        Assertions::pass();
    }

    public function assertNotHandled(Closure|string $match): void
    {
        [$description, $found] = $this->count($match);

        if ($found > 0) {
            Assertions::fail("Expected no request matching {$description} to be handled, but " . self::were($found) . '. ' . $this->listing());
        }

        Assertions::pass();
    }

    public function assertNothingHandled(): void
    {
        if ($this->handled !== []) {
            Assertions::fail('Expected nothing to be handled. ' . $this->listing());
        }

        Assertions::pass();
    }

    private static function call(Closure $callback, ServerRequestInterface $request): ResponseInterface
    {
        $response = $callback($request);

        if (!$response instanceof ResponseInterface) {
            throw new InvalidExpectation('response', 'The response callback must return a ResponseInterface; it returned ' . get_debug_type($response) . '.');
        }

        return $response;
    }

    /** @return array{string, int} */
    private function count(Closure|string $match): array
    {
        $pattern = \is_string($match) ? Pattern::parse($match) : null;
        $found = 0;

        foreach ($this->handled as $request) {
            if ($pattern instanceof Pattern ? $pattern->matches($request) : self::matches($match, $request)) {
                ++$found;
            }
        }

        return [$pattern instanceof Pattern ? $pattern->text : 'the given callback', $found];
    }

    private static function matches(Closure|string $match, ServerRequestInterface $request): bool
    {
        $result = $match instanceof Closure ? $match($request) : null;

        if (!\is_bool($result)) {
            throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
        }

        return $result;
    }

    private static function were(int $found): string
    {
        return $found === 1 ? '1 was' : "{$found} were";
    }

    private function listing(): string
    {
        if ($this->handled === []) {
            return 'Nothing was handled.';
        }

        return "Handled:\n- " . implode("\n- ", array_map(Pattern::describe(...), $this->handled));
    }
}
