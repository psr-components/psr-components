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
     * @param array<string, string> $namespaces
     */
    private function __construct(private array $fastest, private array $namespaces) {}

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
        $namespaces = [];

        foreach ($document->getElementsByTagName('variant') as $variant) {
            $subject = $variant->parentNode;
            $benchmark = $subject?->parentNode;
            $segments = explode('\\', $benchmark instanceof DOMElement ? $benchmark->getAttribute('class') : '');
            $name = array_pop($segments) . '::' . ($subject instanceof DOMElement ? $subject->getAttribute('name') : '');
            $namespaces[$name] = (string) array_pop($segments);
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

            $results[$name][$set] = $best;
        }

        if ($results === []) {
            throw new RuntimeException('The benchmark report has no results; check that phpbench found the benchmarks.');
        }

        return new self($results, $namespaces);
    }

    /**
     * @param list<string> $namespaces
     * @return array<string, float>
     */
    public function ratios(string $baseline, string $candidate, array $namespaces = []): array
    {
        $ratios = [];

        foreach ($this->fastest as $subject => $implementations) {
            if (!array_key_exists($baseline, $implementations) || ($namespaces !== [] && !in_array($this->namespaces[$subject] ?? '', $namespaces, true))) {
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
                $failures[] = sprintf("%s: %s takes %.2fx %s's time (limit %.2fx).", $subject, $candidate, $ratio, $baseline, $limit);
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
                throw new RuntimeException(sprintf('%s has no %s results.', $subject, self::either(array_values($baselines))));
            }

            $table .= $subject . PHP_EOL;

            foreach ($implementations as $implementation => $time) {
                $table .= sprintf('  %-16s%8.3fμs  %.2fx', $implementation, $time, $time / $base) . PHP_EOL;
            }
        }

        return $table;
    }

    private function time(string $subject, string $implementation): float
    {
        return $this->fastest[$subject][$implementation] ?? throw new RuntimeException("{$subject} has no \"{$implementation}\" results.");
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
