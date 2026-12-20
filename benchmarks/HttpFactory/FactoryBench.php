<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\HttpFactory;

use Generator;
use GuzzleHttp\Psr7\HttpFactory as GuzzleFactory;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Factory\HttpFactory;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class FactoryBench
{
    private const string URL = 'https://api.example.com/v1/users?page=2';

    private const array SERVER = [
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/v1/users?page=2',
        'QUERY_STRING' => 'page=2',
        'SCRIPT_NAME' => '/index.php',
        'SCRIPT_FILENAME' => '/app/public/index.php',
        'DOCUMENT_ROOT' => '/app/public',
        'SERVER_NAME' => 'api.example.com',
        'SERVER_PORT' => '443',
        'SERVER_ADDR' => '10.0.0.2',
        'REMOTE_ADDR' => '10.0.0.1',
        'REMOTE_PORT' => '51234',
        'HTTPS' => 'on',
        'HTTP_HOST' => 'api.example.com',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_USER_AGENT' => 'bench/1.0',
        'REQUEST_TIME' => 1_700_000_000,
        'REQUEST_TIME_FLOAT' => 1_700_000_000.123,
    ];

    private RequestFactoryInterface&ResponseFactoryInterface&ServerRequestFactoryInterface&StreamFactoryInterface&UriFactoryInterface $factory;

    private UriInterface $uri;

    private string $json;

    private string $file;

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
        $this->factory = match ($params['name']) {
            'psr-components' => new HttpFactory(),
            'nyholm' => new Psr17Factory(),
            'guzzle' => new GuzzleFactory(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };
        $this->uri = $this->factory->createUri(self::URL);
        $this->json = json_encode(array_fill(0, 16, ['id' => 42, 'name' => 'Ada Lovelace', 'roles' => ['admin', 'editor']]), JSON_THROW_ON_ERROR);
        $this->file = sys_get_temp_dir() . '/psr-components-bench-factory.json';
        file_put_contents($this->file, $this->json);
    }

    public function benchCreateRequest(): void
    {
        $this->factory->createRequest('GET', self::URL);
    }

    public function benchCreateRequestFromUri(): void
    {
        $this->factory->createRequest('GET', $this->uri);
    }

    public function benchCreateResponse(): void
    {
        $this->factory->createResponse(200);
    }

    public function benchCreateStream(): void
    {
        $this->factory->createStream($this->json);
    }

    public function benchCreateStreamFromFile(): void
    {
        $this->factory->createStreamFromFile($this->file)->close();
    }

    public function benchCreateUri(): void
    {
        $this->factory->createUri(self::URL);
    }

    public function benchCreateServerRequest(): void
    {
        $this->factory->createServerRequest('GET', self::URL, self::SERVER);
    }
}
