<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\HttpClient;

use Generator;
use GuzzleHttp\Client as GuzzleClient;
use InvalidArgumentException;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Message\Request;
use RuntimeException;
use Symfony\Component\HttpClient\Psr18Client;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
#[ParamProviders('implementations')]
#[Iterations(5)]
final class ClientBench
{
    private ClientInterface $client;

    /** @var resource|null */
    private $server;

    private RequestInterface $small;

    private RequestInterface $upload;

    private RequestInterface $large;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'psr-components-resilient' => ['name' => 'psr-components-resilient'];
        yield 'guzzle' => ['name' => 'guzzle'];
        yield 'symfony' => ['name' => 'symfony'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->client = match ($params['name']) {
            'psr-components' => new Client(),
            'psr-components-resilient' => Client::resilient(),
            'guzzle' => new GuzzleClient(),
            'symfony' => new Psr18Client(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        $process = proc_open([PHP_BINARY, __DIR__ . '/server.php'], [1 => ['pipe', 'w']], $pipes);

        if ($process === false) {
            throw new RuntimeException('Cannot start the benchmark server.');
        }

        $this->server = $process;
        $port = (int) fgets($pipes[1]);
        $base = "http://127.0.0.1:{$port}";
        $this->small = new Request('GET', "{$base}/small");
        $this->upload = new Request('POST', "{$base}/upload", ['Content-Type' => 'application/octet-stream'], str_repeat('c', 65536));
        $this->large = new Request('GET', "{$base}/large");
        $this->client->sendRequest($this->small);
    }

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        $this->server = null;
    }

    #[Revs(200)]
    public function benchSmallGet(): void
    {
        $this->client->sendRequest($this->small)->getBody()->getContents();
    }

    #[Revs(100)]
    public function benchPost64k(): void
    {
        $this->upload->getBody()->rewind();
        $this->client->sendRequest($this->upload)->getBody()->getContents();
    }

    #[Revs(20)]
    public function benchGet1m(): void
    {
        $this->client->sendRequest($this->large)->getBody()->getContents();
    }
}
