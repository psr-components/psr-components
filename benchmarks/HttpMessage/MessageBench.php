<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\HttpMessage;

use Generator;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class MessageBench
{
    private const string URL = 'https://api.example.com/v1/users?page=2';

    private const array HEADERS = ['Accept' => 'application/json', 'Authorization' => 'Bearer token', 'User-Agent' => 'bench/1.0'];

    private Implementation $implementation;

    private RequestInterface $request;

    private ResponseInterface $response;

    private string $kilobyte;

    public string $sink = '';

    public ?RequestInterface $changed = null;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'nyholm' => ['name' => 'nyholm'];
        yield 'guzzle' => ['name' => 'guzzle'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->implementation = Implementation::named($params['name']);
        $this->request = ($this->implementation->request)('GET', self::URL, self::HEADERS);
        $this->response = ($this->implementation->response)(200, [], str_repeat('x', 65536));
        $this->kilobyte = str_repeat('x', 1024);
    }

    public function benchCreateRequest(): void
    {
        ($this->implementation->request)('GET', self::URL, self::HEADERS);
    }

    public function benchWithHeader(): void
    {
        $this->changed = $this->request->withHeader('X-Request-Id', 'abc123');
    }

    public function benchParseUri(): void
    {
        ($this->implementation->uri)('https://user:pass@example.com:8443/path/to/resource?query=1&b=2#frag');
    }

    public function benchParseUriEncoded(): void
    {
        ($this->implementation->uri)('https://api.example.com/search?q=hello%20world&tags=a%2Cb#top%2Fresults');
    }

    public function benchCreateResponse(): void
    {
        ($this->implementation->response)(200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], $this->kilobyte);
    }

    public function benchReadBody(): void
    {
        $this->sink = (string) $this->response->getBody();
    }
}
