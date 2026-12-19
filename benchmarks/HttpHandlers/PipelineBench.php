<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\HttpHandlers;

use Closure;
use Generator;
use InvalidArgumentException;
use Laminas\Stratigility\MiddlewarePipe;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use PsrComponents\Container\Container;
use PsrComponents\Http\Handlers\Pipeline;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;
use Relay\Relay;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class PipelineBench
{
    private const int DEPTH = 10;

    private ServerRequestInterface $request;

    /** @var Closure(ServerRequestInterface): ResponseInterface */
    private Closure $handle;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        foreach (['psr-components', 'psr-components-lazy', 'psr-components-nested', 'relay', 'stratigility'] as $name) {
            yield $name => ['name' => $name];
        }
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->request = new ServerRequest('GET', '/orders/7');
        $fallback = new Responds(new Response(200));
        $middleware = array_map(static fn(int $index): PassThrough => new PassThrough(), range(1, self::DEPTH));

        $this->handle = match ($params['name']) {
            'psr-components' => new Pipeline($middleware, $fallback)->handle(...),
            'psr-components-lazy' => self::lazy($fallback),
            'psr-components-nested' => new Pipeline([new Pipeline($middleware)], $fallback)->handle(...),
            'relay' => new Relay([...$middleware, $fallback])->handle(...),
            'stratigility' => self::stratigility($middleware, $fallback),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        ($this->handle)($this->request);
    }

    public function benchHandle(): void
    {
        ($this->handle)($this->request);
    }

    /** @return Closure(ServerRequestInterface): ResponseInterface */
    private static function lazy(Responds $fallback): Closure
    {
        return new Pipeline(array_fill(0, self::DEPTH, PassThrough::class), $fallback, new Container())->handle(...);
    }

    /**
     * @param list<PassThrough> $middleware
     * @return Closure(ServerRequestInterface): ResponseInterface
     */
    private static function stratigility(array $middleware, Responds $fallback): Closure
    {
        $pipe = new MiddlewarePipe();

        foreach ($middleware as $entry) {
            $pipe->pipe($entry);
        }

        return static fn(ServerRequestInterface $request): ResponseInterface => $pipe->process($request, $fallback);
    }
}
