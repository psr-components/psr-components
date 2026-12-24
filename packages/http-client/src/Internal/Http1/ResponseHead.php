<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http1;

/**
 * @internal
 */
final readonly class ResponseHead
{
    /**
     * @param array<int|string, list<string>> $headers
     * @param array<string, string> $names
     */
    public function __construct(
        public int $status,
        public string $reason,
        public string $version,
        public array $headers,
        private array $names,
    ) {}

    /** @return list<string> */
    public function header(string $name): array
    {
        $name = $this->names[strtolower($name)] ?? null;

        return $name === null ? [] : $this->headers[$name];
    }

    public function keepAlive(): bool
    {
        $tokens = array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', implode(',', $this->header('Connection'))));

        return $this->version === '1.1' ? !in_array('close', $tokens, true) : in_array('keep-alive', $tokens, true);
    }
}
