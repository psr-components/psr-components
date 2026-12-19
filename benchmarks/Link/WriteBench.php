<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Link;

use ArrayIterator;
use Closure;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;
use Symfony\Component\WebLink\HttpHeaderSerializer;
use Symfony\Component\WebLink\Link as SymfonyLink;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class WriteBench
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
        $this->run = match ($params['name']) {
            'psr-components' => self::ours(),
            'symfony' => self::symfony(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        ($this->run)();
    }

    public function benchWrite(): void
    {
        ($this->run)();
    }

    private static function ours(): Closure
    {
        $links = new Links(...array_map(static fn(int $page): Link => new Link("/items?page={$page}", ['next', 'preload'], ['title' => "Page {$page}"]), range(1, 5)));

        return static fn(): string => (string) $links;
    }

    private static function symfony(): Closure
    {
        $links = array_map(static fn(int $page): SymfonyLink => new SymfonyLink('next', "/items?page={$page}")->withRel('preload')->withAttribute('title', "Page {$page}"), range(1, 5));
        $serializer = new HttpHeaderSerializer();

        $iterator = new ArrayIterator($links);

        return static fn(): ?string => $serializer->serialize($iterator);
    }
}
