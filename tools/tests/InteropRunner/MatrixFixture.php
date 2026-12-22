<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Tests\InteropRunner;

final class MatrixFixture
{
    /** @return array<array-key, mixed> */
    public static function results(): array
    {
        $results = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/interop-runner/results.json'), true);

        return \is_array($results) ? $results : [];
    }

    /** @return array<array-key, mixed> */
    public static function with(string $case, ?string $result): array
    {
        $results = self::results();
        $pairs = \is_array($results['results'] ?? null) ? $results['results'] : [];

        foreach ($pairs as $pair => $tests) {
            foreach (\is_array($tests) ? $tests : [] as $index => $test) {
                if (\is_array($test) && ($test['name'] ?? null) === $case) {
                    $pairs[$pair][$index]['result'] = $result;
                }
            }
        }

        $results['results'] = $pairs;

        return $results;
    }
}
