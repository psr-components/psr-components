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
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Nghttpd;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Request;
use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
#[ParamProviders('implementations')]
#[Iterations(5)]
final class Http2Bench
{
    private ClientInterface $client;

    private ?HttpClientInterface $symfony = null;

    private ?Nghttpd $server = null;

    private RequestInterface $small;

    /** @var list<RequestInterface> */
    private array $twenty = [];

    /** @var list<string> */
    private array $twentyUrls = [];

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        if (Nghttpd::path() === null) {
            return;
        }

        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'psr-components-resilient' => ['name' => 'psr-components-resilient'];
        yield 'guzzle' => ['name' => 'guzzle'];
        yield 'symfony' => ['name' => 'symfony'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $authority = Certificates::authority()['caFile'];

        if ($params['name'] === 'symfony') {
            $this->symfony = HttpClient::create(['cafile' => $authority]);
        }

        $this->client = match ($params['name']) {
            'psr-components' => new Client(tls: new Tls(caFile: $authority)),
            'psr-components-resilient' => Client::resilient(new Client(tls: new Tls(caFile: $authority))),
            'guzzle' => new GuzzleClient(['version' => 2.0, 'verify' => $authority]),
            'symfony' => new Psr18Client($this->symfony),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        $server = Nghttpd::start(true, ['small' => str_repeat('a', 1024)]);
        $this->server = $server;
        $this->small = new Request('GET', $server->uri('/small'));
        $this->twentyUrls = array_map(static fn(int $i): string => $server->uri('/small?' . $i), range(1, 20));
        $this->twenty = array_map(static fn(string $url): RequestInterface => new Request('GET', $url), $this->twentyUrls);

        $probe = $this->symfony?->request('GET', $this->twentyUrls[0]);
        $probe?->getContent();
        $negotiated = $probe === null ? $this->client->sendRequest($this->small)->getProtocolVersion() === '2' : $probe->getInfo('http_version') === CURL_HTTP_VERSION_2_0;

        if (!$negotiated) {
            throw new RuntimeException("{$params['name']} did not negotiate HTTP/2.");
        }
    }

    public function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    #[Revs(200)]
    public function benchSmallGetH2(): void
    {
        $this->client->sendRequest($this->small)->getBody()->getContents();
    }

    #[Revs(20)]
    public function benchConcurrent20H2(): void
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
