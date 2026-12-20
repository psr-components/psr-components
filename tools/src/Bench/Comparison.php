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
            $set = $variant->getElementsByTagName('parameter-set')->item(0)?->getAttribute('name') ?? '';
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
     * @param list<string> $namespaces
     * @return array<string, float>
     */
    public function ratios(string $baseline, string $candidate, array $namespaces = []): array
    {
        $ratios = [];

        foreach ($this->fastest as $subject => $implementations) {
            if (!array_key_exists($baseline, $implementations) || ($namespaces !== [] && !$this->within($subject, $namespaces))) {
                continue;
            }

            $ratios[$subject] = $this->time($subject, $candidate) / $implementations[$baseline];
        }

        if ($ratios === []) {
            throw new RuntimeException($namespaces === [] ? "No subject has \"{$baseline}\" results." : sprintf('No subject in %s has "%s" results.', self::either($namespaces), $baseline));
        }

        return $ratios;
    }

    /**
     * @param list<string> $namespaces
     * @param list<string> $reported
     * @return list<string>
     */
    public function failures(string $baseline, string $candidate, float $limit, array $namespaces = [], array $reported = []): array
    {
        $failures = [];

        foreach ($this->ratios($baseline, $candidate, $namespaces) as $subject => $ratio) {
            if ($ratio > $limit && !in_array($subject, $reported, true)) {
                $failures[] = sprintf("%s: %s takes %.2fx %s's time (limit %.2fx).", $this->name($subject), $candidate, $ratio, $baseline, $limit);
            }
        }

        return $failures;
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
                throw new RuntimeException(sprintf('%s has no %s results.', $this->name($subject), self::either(array_values($baselines))));
            }

            $table .= $this->name($subject) . PHP_EOL;

            foreach ($implementations as $implementation => $time) {
                $table .= sprintf('  %-16s%8.3fμs  %.2fx', $implementation, $time, $time / $base) . PHP_EOL;
            }
        }

        return $table;
    }

    private function time(string $subject, string $implementation): float
    {
        return $this->fastest[$subject][$implementation] ?? throw new RuntimeException("{$this->name($subject)} has no \"{$implementation}\" results.");
    }

    private function name(string $subject): string
    {
        return $this->names[$subject] ?? $subject;
    }

    /** @param list<string> $namespaces */
    private function within(string $subject, array $namespaces): bool
    {
        return in_array(explode('\\', $this->namespaces[$subject] ?? '')[0], $namespaces, true);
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
