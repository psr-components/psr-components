<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\CircularDependency;
use PsrComponents\Container\Exceptions\InvalidContainer;
use PsrComponents\Container\Exceptions\InvalidDefinition;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Exceptions\ScopeViolation;
use PsrComponents\Container\PlanReport;
use ReflectionClass;

/**
 * @internal
 */
final class Planner
{
    /** @var array<string, Plan|string> */
    private array $plans = [];

    /** @var array<string, array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>}> */
    private array $nodes = [];

    /** @var list<ContainerExceptionInterface> */
    private array $problems = [];

    /** @var array<class-string, Plan> */
    private array $found = [];

    /** @var array<string, true> */
    private array $grey = [];

    /** @var array<string, true> */
    private array $black = [];

    /** @var list<string> */
    private array $queue = [];

    /**
     * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     */
    public function __construct(private readonly array $definitions) {}

    /**
     * @param list<string> $roots
     * @return array{PlanReport, array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>}
     */
    public function check(array $roots): array
    {
        $strict = [];
        $lenient = [];

        foreach ($roots as $root) {
            $root = ltrim($root, '\\');

            if (str_ends_with($root, '\\')) {
                foreach (Classes::under($root) as $class) {
                    $lenient[$class] = true;
                }
            } else {
                $strict[$root] = true;
            }
        }

        $problems = [];

        foreach (array_keys($this->definitions) as $id) {
            $strict[$id] = true;
            $canonical = Reflector::name($id);

            if ($canonical !== null && $canonical !== $id) {
                $problem = new InvalidDefinition($id, \sprintf('differs from the class name %s in case, so a dependency typed %s never reaches it. Key it as %s::class.', $canonical, $canonical, $canonical));
                $problems[$problem->getMessage()] = $problem;
            }
        }

        $planned = [];
        $skipped = [];

        foreach (array_keys($strict) as $id) {
            [$found, $plans] = $this->walk($id);

            foreach ($found as $problem) {
                $problems[$problem->getMessage()] ??= $problem;
            }

            $planned += $plans;
        }

        foreach (array_keys($lenient) as $class) {
            if (isset($strict[$class])) {
                continue;
            }

            $reason = $this->unservable($class);

            if ($reason !== null) {
                $skipped[$class] = $reason;

                continue;
            }

            [$found, $plans] = $this->walk($class);

            foreach ($found as $problem) {
                $problems[$problem->getMessage()] ??= $problem;
            }

            $planned += $plans;
        }

        if ($problems !== []) {
            throw new InvalidContainer(array_values($problems));
        }

        ksort($planned);

        return [
            new PlanReport(array_keys($planned), $skipped),
            array_map(static fn(Plan $plan): array => $plan->export(), $planned),
        ];
    }

    private function unservable(string $class): ?string
    {
        $node = $this->node($class);

        if ($node['missing'] !== null) {
            return new NotFound($class, Reasons::missing($class, $node['missing']))->getMessage();
        }

        if ($node['builtin']) {
            return $this->walk($class)[0][0]->getMessage();
        }

        return null;
    }

    /**
     * @return array{list<ContainerExceptionInterface>, array<class-string, Plan>}
     */
    private function walk(string $id): array
    {
        $node = $this->node($id);

        if ($node['missing'] !== null) {
            return [[new NotFound($id, Reasons::missing($id, $node['missing']))], []];
        }

        $this->problems = [];
        $this->found = [];
        $this->black = [];
        $this->queue = [$id];

        while ($this->queue !== []) {
            $next = array_shift($this->queue);

            if (!isset($this->black[$next])) {
                $this->visit($next, []);
            }
        }

        return [$this->problems, $this->found];
    }

    /**
     * @param list<string> $stack
     */
    private function visit(string $id, array $stack): void
    {
        $node = $this->node($id);
        $path = [...$stack, $id];
        $this->grey[$id] = true;

        if ($node['plan'] !== null) {
            $this->found[$node['plan']->class] = $node['plan'];
        }

        foreach ($node['faults'] as [$step, $reason]) {
            $full = $step === null ? $path : [...$path, $step];
            $this->problems[] = new ResolutionFailed($full[0], $full, $reason);
        }

        $owner = !$node['alias'] && !$node['scoped'];

        foreach ($node['edges'] as $target) {
            $chain = $this->chase($target);
            $final = $chain[\count($chain) - 1];

            if ($owner && $this->node($final)['scoped']) {
                $this->problems[] = new ScopeViolation($id, $final, [...$path, ...$chain]);
            } elseif ($this->node($target)['lazy']) {
                $this->queue[] = $target;
            } elseif (isset($this->grey[$target])) {
                $at = (int) array_search($target, $path, true);
                $this->problems[] = new CircularDependency([...\array_slice($path, $at), $target]);
            } elseif (!isset($this->black[$target])) {
                $this->visit($target, $path);
            }
        }

        unset($this->grey[$id]);
        $this->black[$id] = true;
    }

    /**
     * @return non-empty-list<string>
     */
    private function chase(string $target): array
    {
        $chain = [$target];

        while (true) {
            $node = $this->node($chain[\count($chain) - 1]);
            $next = $node['edges'][0] ?? null;

            if (!$node['alias'] || $next === null || \in_array($next, $chain, true)) {
                return $chain;
            }

            $chain[] = $next;
        }
    }

    /**
     * @return array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>}
     */
    private function node(string $id): array
    {
        return $this->nodes[$id] ??= $this->describe($id);
    }

    /**
     * @return array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>}
     */
    private function describe(string $id): array
    {
        $node = ['alias' => false, 'scoped' => false, 'lazy' => false, 'builtin' => false, 'plan' => null, 'missing' => null, 'edges' => [], 'faults' => []];

        if ($id === ContainerInterface::class || $id === Container::class) {
            return $node;
        }

        $definition = $this->definitions[$id] ?? null;

        if ($definition instanceof Instance) {
            return $node;
        }

        if ($definition instanceof Factory) {
            return ['scoped' => $definition->scoped] + $node;
        }

        if ($definition instanceof Alias) {
            return $this->alias($definition->target, $node);
        }

        $given = [];

        if ($definition instanceof Autowired) {
            $plan = $this->plan($definition->class);

            if (\is_string($plan)) {
                return ['faults' => [[null, Reasons::concrete($definition->class, $plan)]]] + $node;
            }

            $scoped = $definition->scoped || $plan->scoped;
            $lazy = $definition->lazy || $plan->lazy;
            $given = $definition->arguments;
        } else {
            $plan = $this->plan($id);

            if (\is_string($plan)) {
                $canonical = Reflector::name($id);

                if ($canonical === ContainerInterface::class || $canonical === Container::class) {
                    return $node;
                }

                return $canonical !== null && $canonical !== $id && isset($this->definitions[$canonical])
                    ? $this->alias($canonical, $node)
                    : ['missing' => $plan] + $node;
            }

            if ($plan->class !== $id) {
                return $this->alias($plan->class, $node);
            }

            $scoped = $plan->scoped;
            $lazy = $plan->lazy;
        }

        $edges = [];
        $faults = [];
        $builtin = false;

        if ($lazy && new ReflectionClass($plan->class)->isInternal()) {
            $faults[] = [null, Reasons::lazy($plan->class, \sprintf('%s is an internal class, which PHP cannot make lazy.', $plan->class))];
        }

        $names = [];

        foreach ($plan->parameters as [$name, $class, $type, $optional]) {
            $names[$name] = true;

            if (\array_key_exists($name, $given)) {
                continue;
            }

            if ($class === null) {
                if (!$optional) {
                    $faults[] = [$type . ' $' . $name, Reasons::builtin($name)];
                    $builtin = true;
                }

                continue;
            }

            $known = $this->known($class);

            if ($known === true) {
                $edges[] = $class;
            } elseif (!$optional) {
                $faults[] = [$type . ' $' . $name, Reasons::unbound($class, $known)];
            }
        }

        $unknown = array_keys(array_diff_key($given, $names));

        if ($unknown !== []) {
            $faults[] = [null, Reasons::arguments($unknown, $plan->class)];
        }

        return ['scoped' => $scoped, 'lazy' => $lazy, 'builtin' => $builtin, 'plan' => $plan, 'edges' => $edges, 'faults' => $faults] + $node;
    }

    /**
     * @param array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>} $node
     * @return array{alias: bool, scoped: bool, lazy: bool, builtin: bool, plan: ?Plan, missing: ?string, edges: list<string>, faults: list<array{?string, string}>}
     */
    private function alias(string $target, array $node): array
    {
        $known = $this->known($target);

        return $known === true
            ? ['alias' => true, 'edges' => [$target]] + $node
            : ['alias' => true, 'faults' => [[$target, Reasons::unbound($target, $known)]]] + $node;
    }

    private function known(string $class): true|string
    {
        if ($class === ContainerInterface::class || $class === Container::class || isset($this->definitions[$class])) {
            return true;
        }

        $plan = $this->plan($class);

        if (!\is_string($plan)) {
            return true;
        }

        $canonical = Reflector::name($class);

        return $canonical !== null && $canonical !== $class && ($canonical === ContainerInterface::class || $canonical === Container::class || isset($this->definitions[$canonical])) ? true : $plan;
    }

    private function plan(string $id): Plan|string
    {
        return $this->plans[$id] ??= Reflector::plan(ltrim($id, '\\'));
    }
}
