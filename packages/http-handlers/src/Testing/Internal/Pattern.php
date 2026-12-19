<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Testing\Internal;

use Psr\Http\Message\ServerRequestInterface;
use PsrComponents\Http\Handlers\Testing\InvalidExpectation;

/**
 * @internal
 */
final readonly class Pattern
{
    /** @param non-empty-string $target */
    private function __construct(public string $text, private ?string $method, private string $target) {}

    public static function parse(string $pattern): self
    {
        $text = trim($pattern);

        if ($text === '') {
            throw new InvalidExpectation('pattern', 'The pattern is empty. Use a path such as /orders/*, optionally after a method, or * for every request.');
        }

        $method = null;
        $target = $text;

        if (preg_match('/^([!#$%&\'*+\-.^_`|~0-9A-Za-z]+)\s+(\S.*)$/sD', $text, $parts) === 1) {
            $method = $parts[1] === '*' ? null : strtoupper($parts[1]);
            $target = $parts[2];
        }

        return new self($text, $method, '/^' . str_replace('\\*', '.*', preg_quote($target, '/')) . '$/sD');
    }

    public static function describe(ServerRequestInterface $request): string
    {
        return addcslashes($request->getMethod() . ' ' . self::target($request), "\0..\37\177");
    }

    public function matches(ServerRequestInterface $request): bool
    {
        if ($this->method !== null && $this->method !== strtoupper($request->getMethod())) {
            return false;
        }

        return preg_match($this->target, self::target($request)) === 1;
    }

    private static function target(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $query = $uri->getQuery();

        return $uri->getPath() . ($query === '' ? '' : '?' . $query);
    }
}
