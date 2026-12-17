<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Internal\RequestValidator;
use PsrComponents\Http\Factory\HttpFactory;

final readonly class Client implements ClientInterface
{
    public function __construct(
        float $connectTimeout = 10,
        float $timeout = 30,
        int $redirects = 5,
        private ResponseFactoryInterface $responseFactory = new HttpFactory(),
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
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        RequestValidator::check($request);

        return $this->responseFactory->createResponse(501, 'Not Implemented');
    }
}
