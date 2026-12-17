<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Testing\Internal;

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Testing\InvalidExpectation;

/**
 * @internal
 */
final readonly class Pattern
{
    /** @param non-empty-string $uri */
    private function __construct(public string $text, private ?string $method, private string $uri) {}

    public static function parse(string $pattern): self
    {
        $text = trim($pattern);

        if ($text === '') {
            throw new InvalidExpectation('pattern', 'The pattern is empty. Use a URI such as https://api.example.com/users/*, optionally after a method, or * for every request.');
        }

        $method = null;
        $uri = $text;

        if (preg_match('/^([!#$%&\'*+\-.^_`|~0-9A-Za-z]+)\s+(\S.*)$/sD', $text, $parts) === 1) {
            $method = $parts[1] === '*' ? null : strtoupper($parts[1]);
            $uri = $parts[2];
        }

        return new self($text, $method, '/^' . str_replace('\\*', '.*', preg_quote($uri, '/')) . '$/sD');
    }

    public static function describe(RequestInterface $request): string
    {
        return addcslashes($request->getMethod() . ' ' . self::uri($request), "\0..\37\177");
    }

    public function matches(RequestInterface $request): bool
    {
        if ($this->method !== null && $this->method !== strtoupper($request->getMethod())) {
            return false;
        }

        return preg_match($this->uri, self::uri($request)) === 1;
    }

    private static function uri(RequestInterface $request): string
    {
        return (string) $request->getUri()->withUserInfo('');
    }
}
