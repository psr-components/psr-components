<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Link;

use Closure;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use PsrComponents\Link\Links;
use Symfony\Component\WebLink\HttpHeaderParser;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class ParseBench
{
    private Closure $run;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        foreach (['psr-components', 'symfony'] as $name) {
            yield $name => ['name' => $name];
        }
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $header = '<https://api.github.com/repositories/1300192/issues?page=2>; rel="prev", <https://api.github.com/repositories/1300192/issues?page=4>; rel="next", <https://api.github.com/repositories/1300192/issues?page=515>; rel="last", <https://api.github.com/repositories/1300192/issues?page=1>; rel="first"';

        $this->run = match ($params['name']) {
            'psr-components' => static fn(): mixed => Links::from($header)->href('next'),
            'symfony' => self::symfony($header),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        ($this->run)();
    }

    public function benchParse(): void
    {
        ($this->run)();
    }

    private static function symfony(string $header): Closure
    {
        $parser = new HttpHeaderParser();

        return static function () use ($parser, $header): ?string {
            foreach ($parser->parse($header)->getLinksByRel('next') as $link) {
                return $link->getHref();
            }

            return null;
        };
    }
}
