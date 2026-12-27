<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

use FilesystemIterator;
use Override;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final readonly class ApiReference
{
    public static function of(string $sourceDirectory): string
    {
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $types = [];
        $traits = [];

        foreach (self::files($sourceDirectory) as $path) {
            try {
                $nodes = $parser->parse((string) file_get_contents($path)) ?? [];
            } catch (Error $error) {
                throw new RuntimeException("Cannot parse {$path}: {$error->getMessage()}", previous: $error);
            }

            foreach (new NodeTraverser(new NameResolver())->traverse($nodes) as $node) {
                $namespace = $node instanceof Namespace_ ? (string) $node->name : '';

                foreach ($node instanceof Namespace_ ? $node->stmts : [$node] as $type) {
                    if (!$type instanceof ClassLike) {
                        continue;
                    }

                    if ($type instanceof Trait_) {
                        $traits[ltrim("{$namespace}\\{$type->name}", '\\')] = $type;
                    }

                    if (!in_array('Internal', explode('\\', $namespace), true)) {
                        $types[] = [$namespace, $type];
                    }
                }
            }
        }

        usort($types, static fn(array $a, array $b): int => [$a[0], (string) $a[1]->name] <=> [$b[0], (string) $b[1]->name]);

        return implode("\n\n", array_map(static fn(array $type): string => self::render($type[0], $type[1], $traits), $types));
    }

    /**
     * @return list<string>
     */
    private static function files(string $directory): array
    {
        $paths = [];

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ('php' === $file->getExtension()) {
                $paths[] = $file->getPathname();
            }
        }

        sort($paths);

        return $paths;
    }

    /**
     * @param array<string, Trait_> $traits
     */
    private static function render(string $namespace, ClassLike $type, array $traits): string
    {
        $declared = array_map(static fn(ClassMethod $method): string => $method->name->toLowerString(), $type->getMethods());
        $stub = clone $type;
        $stub->stmts = self::members($type, $traits, $declared);
        $stub = new NodeTraverser(new CloningVisitor(), self::stubber($namespace))->traverse([$stub]);

        return "```php\n" . ('' === $namespace ? '' : "namespace {$namespace};\n\n") . new Standard()->prettyPrint($stub) . "\n```";
    }

    /**
     * @param array<string, Trait_> $traits
     * @param list<string> $declared
     *
     * @return list<Stmt>
     */
    private static function members(ClassLike $type, array $traits, array $declared): array
    {
        $members = [];

        foreach ($type->stmts as $member) {
            if ($member instanceof TraitUse) {
                foreach ($member->traits as $name) {
                    $trait = $traits[$name->toString()] ?? null;

                    if (null === $trait) {
                        $members[] = new TraitUse([$name]);

                        continue;
                    }

                    foreach (self::members($trait, $traits, $declared) as $inherited) {
                        if (!$inherited instanceof ClassMethod || !in_array($inherited->name->toLowerString(), $declared, true)) {
                            $members[] = $inherited;
                        }
                    }
                }

                continue;
            }

            if ($member instanceof ClassMethod && $member->isPublic() && self::internal($member)) {
                array_push($members, ...self::promoted($member));

                continue;
            }

            if ($member instanceof EnumCase || (($member instanceof ClassConst || $member instanceof Property || $member instanceof ClassMethod) && $member->isPublic() && !self::internal($member))) {
                $members[] = $member;
            }
        }

        return $members;
    }

    private static function internal(Node $member): bool
    {
        return 1 === preg_match('/@internal\b/', $member->getDocComment()?->getText() ?? '');
    }

    /**
     * @return list<Property>
     */
    private static function promoted(ClassMethod $method): array
    {
        $properties = [];

        foreach ($method->params as $param) {
            if ($param->isPublic() && $param->var instanceof Variable && is_string($param->var->name)) {
                $properties[] = new Property($param->flags, [new PropertyItem($param->var->name)], [], $param->type, $param->attrGroups);
            }
        }

        return $properties;
    }

    private static function stubber(string $namespace): NodeVisitorAbstract
    {
        return new class ($namespace) extends NodeVisitorAbstract {
            public function __construct(private readonly string $namespace) {}

            #[Override]
            public function enterNode(Node $node): ?Node
            {
                $node->setAttribute('comments', []);

                if ($node instanceof ClassLike || $node instanceof ClassMethod || $node instanceof ClassConst || $node instanceof Property || $node instanceof EnumCase || $node instanceof Param || $node instanceof PropertyHook) {
                    $node->attrGroups = [];
                }

                if ($node instanceof ClassMethod) {
                    $node->stmts = null;
                }

                if ($node instanceof PropertyHook) {
                    $node->body = null;
                }

                if ($node instanceof Param && !$node->isPublic()) {
                    $node->flags = 0;
                }

                if ($node instanceof FullyQualified && str_starts_with($node->toString(), ltrim("{$this->namespace}\\", '\\'))) {
                    return new Name(substr($node->toString(), '' === $this->namespace ? 0 : strlen($this->namespace) + 1));
                }

                return null;
            }
        };
    }
}
