<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Testing;

use Closure;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Internal\RequestValidator;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Testing\Internal\Assertions;
use PsrComponents\Http\Client\Testing\Internal\Pattern;

final class FakeClient implements ClientInterface
{
    /** @var list<array{Pattern, Closure|list<ResponseInterface|NetworkFailure>|NetworkFailure}> */
    private array $definitions = [];

    /** @var array<int, int> */
    private array $positions = [];

    /** @var list<RequestInterface> */
    private array $sent = [];

    /**
     * @param ResponseInterface|Closure(RequestInterface): ResponseInterface|list<ResponseInterface|NetworkFailure> $response
     */
    public function respond(string $pattern, ResponseInterface|Closure|array $response): void
    {
        $parsed = Pattern::parse($pattern);

        if (is_array($response)) {
            $response = self::responses($parsed, $response);
        }

        $this->definitions[] = [$parsed, $response instanceof ResponseInterface ? [$response] : $response];
    }

    public function fail(string $pattern, NetworkFailure $failure = NetworkFailure::Connect): void
    {
        $this->definitions[] = [Pattern::parse($pattern), $failure];
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        RequestValidator::check($request);
        $this->sent[] = $request;

        foreach ($this->definitions as $index => [$pattern, $answer]) {
            if ($pattern->matches($request)) {
                return $this->answer($index, $pattern, $answer, $request);
            }
        }

        Assertions::fail('No response is defined for ' . Pattern::describe($request) . '. ' . $this->defined());
    }

    /** @return list<RequestInterface> */
    public function sent(): array
    {
        return $this->sent;
    }

    public function reset(): void
    {
        $this->sent = [];
    }

    public function assertSent(Closure|string $match, ?int $times = null): void
    {
        if ($times !== null && $times < 0) {
            throw new InvalidExpectation('times', "The expected number of sent requests must be zero or greater; got {$times}.");
        }

        [$description, $found] = $this->count($match);

        if ($times === null && $found === 0) {
            Assertions::fail("Expected a request matching {$description} to be sent. " . $this->listing());
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected a request matching {$description} to be sent " . ($times === 1 ? '1 time' : "{$times} times") . ', but ' . self::were($found) . '. ' . $this->listing());
        }

        Assertions::pass();
    }

    public function assertNotSent(Closure|string $match): void
    {
        [$description, $found] = $this->count($match);

        if ($found > 0) {
            Assertions::fail("Expected no request matching {$description} to be sent, but " . self::were($found) . '. ' . $this->listing());
        }

        Assertions::pass();
    }

    public function assertNothingSent(): void
    {
        if ($this->sent !== []) {
            Assertions::fail('Expected nothing to be sent. ' . $this->listing());
        }

        Assertions::pass();
    }

    /**
     * @param array<mixed> $responses
     * @return list<ResponseInterface|NetworkFailure>
     */
    private static function responses(Pattern $pattern, array $responses): array
    {
        if ($responses === []) {
            throw new InvalidExpectation('response', "The list of responses for {$pattern->text} is empty. Pass at least one response.");
        }

        $list = [];

        foreach (array_values($responses) as $index => $response) {
            if (!$response instanceof ResponseInterface && !$response instanceof NetworkFailure) {
                throw new InvalidExpectation('response', "The list of responses for {$pattern->text} must hold only ResponseInterface objects or NetworkFailure cases; item {$index} is " . get_debug_type($response) . '.');
            }

            $list[] = $response;
        }

        return $list;
    }

    /** @param Closure|list<ResponseInterface|NetworkFailure>|NetworkFailure $answer */
    private function answer(int $index, Pattern $pattern, Closure|array|NetworkFailure $answer, RequestInterface $request): ResponseInterface
    {
        if ($answer instanceof NetworkFailure) {
            self::simulate($answer, $request);
        }

        if ($answer instanceof Closure) {
            $response = $answer($request);

            if (!$response instanceof ResponseInterface) {
                throw new InvalidExpectation('response', "The response callback for {$pattern->text} must return a ResponseInterface; it returned " . get_debug_type($response) . '.');
            }

            return self::rewound($response);
        }

        $position = $this->positions[$index] ?? 0;
        $this->positions[$index] = min($position + 1, count($answer) - 1);
        $next = $answer[$position];

        if ($next instanceof NetworkFailure) {
            self::simulate($next, $request);
        }

        return self::rewound($next);
    }

    private static function simulate(NetworkFailure $failure, RequestInterface $request): never
    {
        throw new NetworkError($request, $failure, self::mayHaveBeenSent($failure), "the fake client simulated a {$failure->name} failure");
    }

    private static function mayHaveBeenSent(NetworkFailure $failure): bool
    {
        return match ($failure) {
            NetworkFailure::Resolve, NetworkFailure::Connect, NetworkFailure::Tls => false,
            NetworkFailure::Timeout, NetworkFailure::Closed => true,
        };
    }

    private static function rewound(ResponseInterface $response): ResponseInterface
    {
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $response;
    }

    /** @return array{string, int} */
    private function count(Closure|string $match): array
    {
        $pattern = is_string($match) ? Pattern::parse($match) : null;
        $found = 0;

        foreach ($this->sent as $request) {
            if ($pattern instanceof Pattern ? $pattern->matches($request) : self::matches($match, $request)) {
                ++$found;
            }
        }

        return [$pattern instanceof Pattern ? $pattern->text : 'the given callback', $found];
    }

    private static function matches(Closure|string $match, RequestInterface $request): bool
    {
        $result = $match instanceof Closure ? $match($request) : null;

        if (!is_bool($result)) {
            throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
        }

        return $result;
    }

    private static function were(int $found): string
    {
        return $found === 1 ? '1 was' : "{$found} were";
    }

    private function defined(): string
    {
        if ($this->definitions === []) {
            return 'Nothing is defined; call respond() first.';
        }

        return "Defined:\n- " . implode("\n- ", array_map(static fn(array $definition): string => $definition[0]->text, $this->definitions));
    }

    private function listing(): string
    {
        if ($this->sent === []) {
            return 'Nothing was sent.';
        }

        return "Sent:\n- " . implode("\n- ", array_map(Pattern::describe(...), $this->sent));
    }
}
