<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Bench;

use DOMDocument;
use DOMElement;
use RuntimeException;

final readonly class Comparison
{
    /**
     * @param array<string, array<string, float>> $fastest
     * @param array<string, string> $names
     * @param array<string, string> $namespaces
     */
    private function __construct(private array $fastest, private array $names, private array $namespaces) {}

    public static function fromXml(string $xml): self
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $xml !== '' && $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            throw new RuntimeException('The benchmark report is not valid XML.');
        }

        $results = [];
        $names = [];
        $namespaces = [];

        foreach ($document->getElementsByTagName('variant') as $variant) {
            $subject = $variant->parentNode;
            $benchmark = $subject?->parentNode;
            $set = $variant->getElementsByTagName('parameter-set')->item(0)?->getAttribute('name') ?? '';

            if ($set === '') {
                continue;
            }

            $class = ltrim($benchmark instanceof DOMElement ? $benchmark->getAttribute('class') : '', '\\');
            $method = $subject instanceof DOMElement ? $subject->getAttribute('name') : '';
            $key = "{$class}::{$method}";
            $segments = explode('\\', $class);
            $short = array_pop($segments);
            $root = array_search('Benchmarks', $segments, true);
            $namespace = $root === false ? '' : implode('\\', array_slice($segments, $root + 1));
            $name = ($namespace === '' ? '' : $namespace . '\\') . "{$short}::{$method}";
            $names[$key] = $name;
            $namespaces[$key] = $namespace;
            $times = [];

            foreach ($variant->getElementsByTagName('iteration') as $iteration) {
                $times[] = (float) $iteration->getAttribute('time-avg');
            }

            if ($times === []) {
                throw new RuntimeException("{$name} ({$set}) has no iterations.");
            }

            $best = min($times);

            if ($best <= 0.0) {
                throw new RuntimeException("{$name} ({$set}) has a time that is not positive.");
            }

            $results[$key][$set] = $best;
        }

        if ($results === []) {
            throw new RuntimeException('The benchmark report has no results; check that phpbench found the benchmarks.');
        }

        return new self($results, $names, $namespaces);
    }

    /**
     * @param array<string, list<string>> $competitors
     * @param list<string> $reported
     * @return list<string>
     */
    public function failures(array $competitors, string $candidate, float $limit, array $reported = []): array
    {
        $missing = [];
        $slow = [];

        foreach ($this->fastest as $subject => $implementations) {
            $rivals = $competitors[$this->segment($subject)] ?? [];

            if ($rivals === [] || in_array($subject, $reported, true)) {
                continue;
            }

            $fastest = null;

            foreach ($rivals as $rival) {
                if (array_key_exists($rival, $implementations) && ($fastest === null || $implementations[$rival] < $implementations[$fastest])) {
                    $fastest = $rival;
                }
            }

            if ($fastest === null || !array_key_exists($candidate, $implementations)) {
                $absent = [...array_key_exists($candidate, $implementations) ? [] : [$candidate], ...$fastest === null ? $rivals : []];
                $missing[] = sprintf('%s has no %s results; a gated subject needs "%s" and %s results.', $this->names[$subject], self::either($absent), $candidate, self::either($rivals));

                continue;
            }

            $ratio = $implementations[$candidate] / $implementations[$fastest];

            if ($ratio > $limit) {
                $slow[] = sprintf("%s: %s takes %.2fx %s's time (limit %.2fx).", $this->names[$subject], $candidate, $ratio, $fastest, $limit);
            }
        }

        return [...$missing, ...$slow];
    }

    /** @param list<string> $namespaces */
    public function covers(array $namespaces): bool
    {
        return array_any(array_keys($this->fastest), fn(string $subject): bool => in_array($this->segment($subject), $namespaces, true));
    }

    public function ran(string $class): bool
    {
        return array_any(array_keys($this->fastest), static fn(string $subject): bool => str_starts_with($subject, $class . '::'));
    }

    public function table(string ...$baselines): string
    {
        $table = '';

        foreach ($this->fastest as $subject => $implementations) {
            $base = null;

            foreach ($baselines as $baseline) {
                if (array_key_exists($baseline, $implementations)) {
                    $base = $implementations[$baseline];

                    break;
                }
            }

            if ($base === null) {
                throw new RuntimeException(sprintf('%s has no %s results.', $this->names[$subject], self::either(array_values($baselines))));
            }

            $table .= $this->names[$subject] . PHP_EOL;
            $width = array_reduce(array_keys($implementations), static fn(int $widest, string $name): int => max($widest, strlen($name) + 2), 16);

            foreach ($implementations as $implementation => $time) {
                $table .= sprintf("  %-{$width}s%8.3fμs  %.2fx", $implementation, $time, $time / $base) . PHP_EOL;
            }
        }

        return $table;
    }

    public function has(string $subject, string $implementation): bool
    {
        return array_key_exists($implementation, $this->fastest[$subject] ?? []);
    }

    public function name(string $subject): ?string
    {
        return $this->names[$subject] ?? null;
    }

    private function segment(string $subject): string
    {
        return explode('\\', $this->namespaces[$subject] ?? '')[0];
    }

    /** @param list<string> $names */
    private static function either(array $names): string
    {
        $quoted = array_map(static fn(string $name): string => "\"{$name}\"", $names);
        $last = array_pop($quoted);

        return match (count($quoted)) {
            0 => (string) $last,
            1 => "{$quoted[0]} or {$last}",
            default => implode(', ', $quoted) . ", or {$last}",
        };
    }
}
