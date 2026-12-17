<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Internal\Exchange;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\RequestValidator;
use PsrComponents\Http\Factory\HttpFactory;

final readonly class Client implements ClientInterface
{
    private Loop $loop;

    private Connector $connector;

    private Exchange $exchange;

    public function __construct(
        private float $connectTimeout = 10,
        private float $timeout = 30,
        int $redirects = 5,
        private Tls $tls = new Tls(),
        ResponseFactoryInterface $responseFactory = new HttpFactory(),
        StreamFactoryInterface $streamFactory = new HttpFactory(),
    ) {
        if ($timeout <= 0) {
            throw new InvalidOption('timeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 30', $timeout));
        }

        if ($connectTimeout <= 0) {
            throw new InvalidOption('connectTimeout', sprintf('must be greater than 0; got %s. Pass a number of seconds, such as 10', $connectTimeout));
        }

        if ($redirects < 0) {
            throw new InvalidOption('redirects', sprintf('must be 0 or more; got %d. Pass 0 to return redirects instead of following them', $redirects));
        }

        $this->loop = new Loop();
        $this->connector = new Connector($this->loop);
        $this->exchange = new Exchange($responseFactory, $streamFactory);
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        RequestValidator::check($request);
        $deadline = Deadline::in($this->timeout);

        return $this->loop->run(function () use ($request, $deadline): ResponseInterface {
            try {
                $connection = $this->connector->open($request->getUri(), $this->tls, $this->connectTimeout, $deadline);
            } catch (Failure $failure) {
                throw new NetworkError($request, $failure->failure, false, $failure->getMessage());
            }

            try {
                return $this->exchange->send($request, $connection, $deadline);
            } finally {
                $connection->close();
            }
        });
    }
}
