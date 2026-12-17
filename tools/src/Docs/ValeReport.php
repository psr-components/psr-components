<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

use JsonException;
use RuntimeException;

final readonly class ValeReport
{
    /**
     * @return list<string>
     */
    public static function fromJson(string $json): array
    {
        try {
            $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $report = null;
        }

        if (!is_array($report) || ([] !== $report && array_is_list($report))) {
            throw self::invalid($json);
        }

        $alerts = [];

        foreach ($report as $path => $entries) {
            if (!is_array($entries)) {
                throw self::invalid($json);
            }

            array_push($alerts, ...array_map(static fn(mixed $alert): array => self::alert((string) $path, $alert, $json), $entries));
        }

        usort($alerts, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        return array_column($alerts, 3);
    }

    /**
     * @return array{string, int, int, string}
     */
    private static function alert(string $path, mixed $alert, string $json): array
    {
        if (
            !is_array($alert)
            || !isset($alert['Line'], $alert['Span'], $alert['Check'], $alert['Message'])
            || !is_int($alert['Line'])
            || !is_array($alert['Span'])
            || !isset($alert['Span'][0])
            || !is_int($alert['Span'][0])
            || !is_string($alert['Check'])
            || !is_string($alert['Message'])
        ) {
            throw self::invalid($json);
        }

        return [$path, $alert['Line'], $alert['Span'][0], "{$path}:{$alert['Line']}:{$alert['Span'][0]} {$alert['Check']} {$alert['Message']}"];
    }

    private static function invalid(string $json): RuntimeException
    {
        return new RuntimeException('Vale did not return a JSON report: ' . substr($json, 0, 200));
    }
}
