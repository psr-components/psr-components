<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

use FilesystemIterator;
use PhpParser\Error;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final readonly class PublicApi
{
    /**
     * @return list<string>
     */
    public static function of(string $sourceDirectory): array
    {
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $finder = new NodeFinder();
        $symbols = [];

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDirectory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = $file->getPathname();

            if ('php' !== $file->getExtension() || str_contains(substr($path, strlen($sourceDirectory)), '/Internal/')) {
                continue;
            }

            try {
                $nodes = $parser->parse((string) file_get_contents($path)) ?? [];
            } catch (Error $error) {
                throw new RuntimeException("Cannot parse {$path}: {$error->getMessage()}", previous: $error);
            }

            foreach ($finder->findInstanceOf($nodes, ClassLike::class) as $type) {
                if (null === $type->name) {
                    continue;
                }

                $name = $type->name->toString();
                $symbols[] = $name;

                foreach ($type->getMethods() as $method) {
                    $methodName = $method->name->toString();

                    if ('__construct' === $methodName) {
                        foreach ($method->params as $parameter) {
                            if ($parameter->isPromoted() && $parameter->isPublic() && $parameter->var instanceof Variable && is_string($parameter->var->name)) {
                                $symbols[] = "{$name}::\${$parameter->var->name}";
                            }
                        }
                    }

                    if ($method->isPublic() && !str_starts_with($methodName, '__')) {
                        $symbols[] = "{$name}::{$methodName}()";
                    }
                }

                foreach ($type->getConstants() as $constants) {
                    if ($constants->isPublic()) {
                        foreach ($constants->consts as $constant) {
                            $symbols[] = "{$name}::{$constant->name->toString()}";
                        }
                    }
                }

                foreach ($type->getProperties() as $properties) {
                    if ($properties->isPublic()) {
                        foreach ($properties->props as $property) {
                            $symbols[] = "{$name}::\${$property->name->toString()}";
                        }
                    }
                }

                foreach ($finder->findInstanceOf($type->stmts, EnumCase::class) as $case) {
                    $symbols[] = "{$name}::{$case->name->toString()}";
                }
            }
        }

        sort($symbols, SORT_STRING);

        return $symbols;
    }
}
