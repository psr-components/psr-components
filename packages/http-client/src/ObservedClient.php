<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use PsrComponents\Http\Client\Internal\Observer;
use PsrComponents\Http\Client\Internal\Options;

final readonly class ObservedClient implements ClientInterface
{
    private Observer $observer;

    /** @param list<string> $redact */
    public function __construct(
        private ClientInterface $client,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        array $redact = [],
    ) {
        $this->observer = new Observer($dispatcher, $logger, Options::redact($redact));
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->observer->sending($request);
        $started = hrtime(true);

        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $error) {
            $this->observer->failed($request, $error, self::since($started));

            throw $error;
        }

        $this->observer->received($request, $response, self::since($started));

        return $response;
    }

    private static function since(int $started): float
    {
        return (hrtime(true) - $started) / 1_000_000_000;
    }
}
