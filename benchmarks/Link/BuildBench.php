<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Link;

use Closure;
use Fig\Link\GenericLinkProvider;
use Fig\Link\Link as FigLink;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;
use Symfony\Component\WebLink\GenericLinkProvider as SymfonyProvider;
use Symfony\Component\WebLink\Link as SymfonyLink;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class BuildBench
{
    private Closure $run;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        foreach (['psr-components', 'symfony', 'fig'] as $name) {
            yield $name => ['name' => $name];
        }
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->run = match ($params['name']) {
            'psr-components' => static function (): mixed {
                $links = new Links();

                for ($page = 1; $page <= 5; $page++) {
                    $links = $links->withLink(new Link("/items?page={$page}", ['next', 'preload'], ['title' => "Page {$page}"]));
                }

                return $links;
            },
            'symfony' => static function (): mixed {
                $links = new SymfonyProvider();

                for ($page = 1; $page <= 5; $page++) {
                    $links = $links->withLink(new SymfonyLink('next', "/items?page={$page}")->withRel('preload')->withAttribute('title', "Page {$page}"));
                }

                return $links;
            },
            'fig' => static function (): mixed {
                $links = new GenericLinkProvider();

                for ($page = 1; $page <= 5; $page++) {
                    $links = $links->withLink(new FigLink('next', "/items?page={$page}")->withRel('preload')->withAttribute('title', "Page {$page}"));
                }

                return $links;
            },
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        ($this->run)();
    }

    public function benchBuild(): void
    {
        ($this->run)();
    }
}
