<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Bench;

use DOMDocument;
use DOMElement;
use RuntimeException;

final readonly class Comparison
{
    /** @param array<string, array<string, float>> $fastest */
    private function __construct(private array $fastest) {}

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

        foreach ($document->getElementsByTagName('variant') as $variant) {
            $subject = $variant->parentNode;
            $benchmark = $subject?->parentNode;
            $class = $benchmark instanceof DOMElement ? $benchmark->getAttribute('class') : '';
            $name = substr((string) strrchr('\\' . $class, '\\'), 1) . '::' . ($subject instanceof DOMElement ? $subject->getAttribute('name') : '');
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

        return new self($results);
    }

    /** @return array<string, float> */
    public function ratios(string $baseline, string $candidate): array
    {
        $ratios = [];

        foreach ($this->fastest as $subject => $implementations) {
            if (!array_key_exists($baseline, $implementations)) {
                continue;
            }

            $ratios[$subject] = $this->time($subject, $candidate) / $implementations[$baseline];
        }

        if ($ratios === []) {
            throw new RuntimeException("No subject has \"{$baseline}\" results.");
        }

        return $ratios;
    }

    /** @return list<string> */
    public function failures(string $baseline, string $candidate, float $limit): array
    {
        $failures = [];

        foreach ($this->ratios($baseline, $candidate) as $subject => $ratio) {
            if ($ratio > $limit) {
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
