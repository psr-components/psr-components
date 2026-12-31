<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\HttpClient;

use Generator;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use InvalidArgumentException;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Message\Request;
use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
#[ParamProviders('implementations')]
#[Iterations(5)]
final class ClientBench
{
    private ClientInterface $client;

    private ClientInterface $newConnections;

    private string $name = '';

    private ?HttpClientInterface $symfony = null;

    /** @var list<RequestInterface> */
    private array $twenty = [];

    /** @var list<string> */
    private array $twentyUrls = [];

    private string $smallUrl = '';

    /** @var resource|null */
    private $server;

    private RequestInterface $small;

    private RequestInterface $smallClosing;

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
        $this->name = $params['name'];
        $this->client = match ($params['name']) {
            'psr-components' => new Client(),
            'psr-components-resilient' => Client::resilient(),
            'guzzle' => new GuzzleClient(),
            'symfony' => new Psr18Client(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };
        $this->newConnections = match ($params['name']) {
            'guzzle' => new GuzzleClient(['curl' => [CURLOPT_FORBID_REUSE => true]]),
            'symfony' => new Psr18Client(HttpClient::create(['extra' => ['curl' => [CURLOPT_FORBID_REUSE => true]]])),
            default => $this->client,
        };

        $process = proc_open([PHP_BINARY, __DIR__ . '/server.php'], [1 => ['pipe', 'w']], $pipes);

        if ($process === false) {
            throw new RuntimeException('Cannot start the benchmark server.');
        }

        $port = (int) fgets($pipes[1]);

        if ($port === 0) {
            proc_terminate($process);
            proc_close($process);

            throw new RuntimeException('The benchmark server did not say its port.');
        }

        $this->server = $process;
        $base = "http://127.0.0.1:{$port}";
        $this->small = new Request('GET', "{$base}/small");
        $this->smallClosing = new Request('GET', "{$base}/small", ['Connection' => 'close']);
        $this->upload = new Request('POST', "{$base}/upload", ['Content-Type' => 'application/octet-stream'], str_repeat('c', 65536));
        $this->large = new Request('GET', "{$base}/large");
        $this->smallUrl = "{$base}/small";
        $this->twentyUrls = array_map(static fn(int $i): string => "{$base}/small?{$i}", range(1, 20));
        $this->twenty = array_map(static fn(string $url): RequestInterface => new Request('GET', $url), $this->twentyUrls);
        $this->client->sendRequest($this->small);

        if ($this->name === 'symfony') {
            $this->symfony = HttpClient::create();
            $this->symfony->request('GET', $this->smallUrl)->getContent();
        }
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
    public function benchSmallGetNewConnection(): void
    {
        $this->newConnections->sendRequest($this->smallClosing)->getBody()->getContents();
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

    #[Revs(20)]
    public function benchConcurrent20(): void
    {
        $client = $this->client;

        if ($client instanceof GuzzleClient) {
            $promises = array_map(static fn(RequestInterface $request): PromiseInterface => $client->sendAsync($request), $this->twenty);

            /** @var list<ResponseInterface> $responses */
            $responses = Utils::unwrap($promises);

            foreach ($responses as $response) {
                $response->getBody()->getContents();
            }

            return;
        }

        $symfony = $this->symfony;

        if ($symfony instanceof HttpClientInterface) {
            $responses = array_map(static fn(string $url) => $symfony->request('GET', $url), $this->twentyUrls);

            foreach ($responses as $response) {
                $response->getContent();
            }

            return;
        }

        $responses = Client::concurrently($this->client, $this->twenty, limit: 20);
        $responses->throwIfAnyFailed();

        foreach ($responses->responses as $response) {
            $response->getBody()->getContents();
        }
    }
}
