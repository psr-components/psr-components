<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

final readonly class ExternalLinks
{
    public function __construct(public float $timeout = 10.0) {}

    public function status(string $url): ?int
    {
        $status = $this->request($url, 'HEAD');

        if (405 === $status || 501 === $status) {
            return $this->request($url, 'GET');
        }

        return $status;
    }

    private function request(string $url, string $method): ?int
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'ignore_errors' => true,
            'follow_location' => 1,
            'max_redirects' => 5,
            'timeout' => $this->timeout,
            'header' => "User-Agent: psr-components-link-checker\r\n",
        ]]);

        set_error_handler(static fn(): bool => true);

        try {
            $stream = fopen($url, 'r', false, $context);
        } finally {
            restore_error_handler();
        }

        if (false === $stream) {
            return null;
        }

        /** @var list<string> $responseHeaders */
        $responseHeaders = http_get_last_response_headers() ?? [];
        $headers = implode("\n", $responseHeaders);
        fclose($stream);
        preg_match_all('#^HTTP/\S+\s+(\d{3})#m', $headers, $matches);
        $statuses = $matches[1];

        return [] === $statuses ? null : (int) array_last($statuses);
    }
}
