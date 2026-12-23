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
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Tests\Support\Caddy;
use PsrComponents\Http\Client\Tests\Support\Certificates;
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
final class Http3Bench
{
    private ClientInterface $client;

    private ?HttpClientInterface $symfony = null;

    private ?Caddy $server = null;

    private RequestInterface $small;

    private RequestInterface $large;

    /** @var list<RequestInterface> */
    private array $twenty = [];

    /** @var list<string> */
    private array $twentyUrls = [];

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        if (Caddy::path() === null || !defined('CURL_HTTP_VERSION_3') || !self::curlHasHttp3()) {
            return;
        }

        $ours = extension_loaded('psr_http') ? 'psr-components' : 'psr-components-php';

        yield $ours => ['name' => $ours];
        yield 'guzzle' => ['name' => 'guzzle'];
        yield 'symfony' => ['name' => 'symfony'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $authority = Certificates::authority()['caFile'];

        if ($params['name'] === 'symfony') {
            $this->symfony = HttpClient::create(['cafile' => $authority, 'http_version' => '3.0']);
        }

        $this->client = match ($params['name']) {
            'psr-components', 'psr-components-php' => new Client(tls: new Tls(caFile: $authority), http3: Http3::Only),
            'guzzle' => new GuzzleClient(['version' => 3.0, 'verify' => $authority]),
            'symfony' => new Psr18Client($this->symfony),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        $server = Caddy::start(['small' => str_repeat('a', 1024), 'large' => str_repeat('b', 1_048_576)]);
        $this->server = $server;
        $this->small = new Request('GET', $server->uri('/small'));
        $this->large = new Request('GET', $server->uri('/large'));
        $this->twentyUrls = array_map(static fn(int $i): string => $server->uri('/small?' . $i), range(1, 20));
        $this->twenty = array_map(static fn(string $url): RequestInterface => new Request('GET', $url), $this->twentyUrls);

        $probe = $this->symfony?->request('GET', $this->twentyUrls[0]);
        $probe?->getContent();
        $negotiated = $probe === null ? $this->client->sendRequest($this->small)->getProtocolVersion() === '3' : $probe->getInfo('http_version') === CURL_HTTP_VERSION_3;

        if (!$negotiated) {
            throw new RuntimeException("{$params['name']} did not negotiate HTTP/3.");
        }

        if (strlen($this->readLarge()) !== 1_048_576) {
            throw new RuntimeException("{$params['name']} did not read the 1 MiB body whole.");
        }
    }

    public function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    #[Revs(200)]
    public function benchSmallGetH3(): void
    {
        $this->client->sendRequest($this->small)->getBody()->getContents();
    }

    #[Revs(20)]
    public function benchGet1mH3(): void
    {
        $this->readLarge();
    }

    #[Revs(20)]
    public function benchConcurrent20H3(): void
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

    private static function curlHasHttp3(): bool
    {
        $curl = function_exists('curl_version') ? curl_version() : false;
        return is_array($curl) && is_int($curl['features'] ?? null) && ($curl['features'] & CURL_VERSION_HTTP3) !== 0;
    }

    private function readLarge(): string
    {
        return $this->client->sendRequest($this->large)->getBody()->getContents();
    }
}
