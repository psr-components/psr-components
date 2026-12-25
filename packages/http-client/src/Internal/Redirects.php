<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Client\Internal\Io\Connector;
use Uri\Rfc3986\Uri;

/**
 * @internal
 */
final readonly class Redirects
{
    /** @param list<string> $credentials */
    public function __construct(private StreamFactoryInterface $streams, private array $credentials = []) {}

    public function next(RequestInterface $original, RequestInterface $current, ResponseInterface $response): ?RequestInterface
    {
        $status = $response->getStatusCode();
        $location = $response->getHeaderLine('Location');

        if (!in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
            return null;
        }

        $uri = $this->resolve($current->getUri(), $location);

        if (!$uri instanceof UriInterface || (strtolower($current->getUri()->getScheme()) === 'https' && $uri->getScheme() === 'http')) {
            return null;
        }

        $method = strtoupper($current->getMethod());
        $toGet = ($status === 303 && $method !== 'HEAD') || (in_array($status, [301, 302], true) && $method === 'POST');

        if (!$toGet && $method !== 'HEAD' && !Safety::resendable($current)) {
            return null;
        }

        $sameOrigin = Connector::origin($uri) === Connector::origin($original->getUri());
        $userInfo = explode(':', $current->getUri()->getUserInfo(), 2);
        $next = $current->withUri(
            $sameOrigin ? $uri->withUserInfo(rawurldecode($userInfo[0]), isset($userInfo[1]) ? rawurldecode($userInfo[1]) : null) : $uri,
            $sameOrigin && Connector::origin($uri) === Connector::origin($current->getUri()),
        );

        if ($current->getRequestTarget() !== self::target($current->getUri())) {
            $next = $next->withRequestTarget(self::target($next->getUri()));
        }

        if (!$sameOrigin) {
            foreach (array_keys($next->getHeaders()) as $name) {
                if (Redaction::sensitive((string) $name) || in_array(strtolower((string) $name), $this->credentials, true)) {
                    $next = $next->withoutHeader((string) $name);
                }
            }
        }

        if ($toGet) {
            $next = $next->withMethod('GET')->withBody($this->streams->createStream(''))->withoutHeader('Transfer-Encoding');

            foreach (array_keys($next->getHeaders()) as $name) {
                if (str_starts_with(strtolower((string) $name), 'content-')) {
                    $next = $next->withoutHeader((string) $name);
                }
            }
        }

        return $next;
    }

    private function resolve(UriInterface $current, string $location): ?UriInterface
    {
        $base = Uri::parse((string) $current->withUserInfo('')->withFragment(''));
        $target = $base instanceof Uri ? Uri::parse($location, $base) : null;
        $scheme = $target?->getScheme();
        $host = $target?->getRawHost();

        if (!$target instanceof Uri || ($scheme !== 'http' && $scheme !== 'https') || $host === null || $host === '') {
            return null;
        }

        try {
            return $current
                ->withFragment('')
            ->withScheme($scheme)
            ->withUserInfo('')
            ->withHost($host)
            ->withPort($target->getPort())
            ->withPath($target->getRawPath())
            ->withQuery($target->getRawQuery() ?? '');
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function target(UriInterface $uri): string
    {
        $path = $uri->getPath();
        $query = $uri->getQuery();

        return ($path === '' ? '/' : $path) . ($query === '' ? '' : "?{$query}");
    }
}
