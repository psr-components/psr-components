<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Bench;

use DOMDocument;
use DOMElement;
use RuntimeException;

final readonly class Comparison
{
    /** @param array<string, array<string, float>> $medians */
    private function __construct(private array $medians) {}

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

        $medians = [];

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

            if (min($times) <= 0.0) {
                throw new RuntimeException("{$name} ({$set}) has a time that is not positive.");
            }

            $medians[$name][$set] = self::median($times);
        }

        if ($medians === []) {
            throw new RuntimeException('The benchmark report has no results; check that phpbench found the benchmarks.');
        }

        return new self($medians);
    }

    /** @return array<string, float> */
    public function ratios(string $baseline, string $candidate): array
    {
        $ratios = [];

        foreach (array_keys($this->medians) as $subject) {
            $ratios[$subject] = $this->time($subject, $candidate) / $this->time($subject, $baseline);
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

    public function table(string $baseline): string
    {
        $table = '';

        foreach ($this->medians as $subject => $implementations) {
            $base = $this->time($subject, $baseline);
            $table .= $subject . PHP_EOL;

            foreach ($implementations as $implementation => $time) {
                $table .= sprintf('  %-16s%8.3fμs  %.2fx', $implementation, $time, $time / $base) . PHP_EOL;
            }
        }

        return $table;
    }

    private function time(string $subject, string $implementation): float
    {
        return $this->medians[$subject][$implementation] ?? throw new RuntimeException("{$subject} has no \"{$implementation}\" results.");
    }

    /** @param non-empty-list<float> $times */
    private static function median(array $times): float
    {
        sort($times);
        $middle = intdiv(count($times), 2);

        return count($times) % 2 === 1 ? $times[$middle] : ($times[$middle - 1] + $times[$middle]) / 2.0;
    }
}
