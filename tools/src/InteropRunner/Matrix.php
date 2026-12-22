<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use UnexpectedValueException;

final readonly class Matrix
{
    private const string SUCCEEDED = 'succeeded';

    /**
     * @param array<array-key, mixed> $results
     * @param list<string> $expected
     * @return list<string>
     */
    public static function failures(array $results, array $expected): array
    {
        $servers = self::names($results, 'servers');
        $clients = self::names($results, 'clients');
        $pairs = $results['results'] ?? null;

        if ($servers === [] || $clients === [] || !\is_array($pairs) || !array_is_list($pairs) || \count($pairs) !== \count($clients) * \count($servers)) {
            throw new UnexpectedValueException("The results are not the Runner's --json output: it needs servers, clients and one list of tests per client and server.");
        }

        $failures = [];

        foreach (array_keys($pairs) as $index) {
            $server = $servers[$index % \count($servers)];
            $outcomes = [];

            $tests = $pairs[$index];

            if (!\is_array($tests) || !array_is_list($tests)) {
                throw new UnexpectedValueException('A client and server pair in the results has no list of tests; pass the file the Runner wrote with --json.');
            }

            foreach (array_map(self::outcome(...), $tests) as [$name, $result]) {
                $outcomes[$name] = $result;
            }

            foreach ($expected as $case) {
                $outcome = \array_key_exists($case, $outcomes) ? $outcomes[$case] ?? 'not run' : 'missing';

                if ($outcome !== self::SUCCEEDED) {
                    $failures[] = \sprintf('%s/%s: %s', $server, $case, $outcome);
                }
            }
        }

        return $failures;
    }

    /**
     * @param array<array-key, mixed> $results
     * @return list<string>
     */
    private static function names(array $results, string $key): array
    {
        $names = $results[$key] ?? null;
        $invalid = new UnexpectedValueException(\sprintf('The results name no list of %s; pass the file the Runner wrote with --json.', $key));

        if (!\is_array($names) || !array_is_list($names)) {
            throw $invalid;
        }

        return array_map(static fn(mixed $name): string => \is_string($name) ? $name : throw $invalid, $names);
    }

    /** @return array{string, ?string} */
    private static function outcome(mixed $test): array
    {
        $name = \is_array($test) ? $test['name'] ?? null : null;
        $result = \is_array($test) ? $test['result'] ?? null : null;

        if (!\is_string($name) || $result !== null && !\is_string($result)) {
            throw new UnexpectedValueException('A test in the results has no name or a result that is not text; pass the file the Runner wrote with --json.');
        }

        return [$name, $result];
    }
}
