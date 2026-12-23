<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Ngtcp2;

use RuntimeException;

final readonly class Freshness
{
    /**
     * @param list<string> $tags
     * @param list<array{id: string, patched: string}> $advisories
     *
     * @return list<string>
     */
    public static function problems(string $pinned, array $tags, array $advisories): array
    {
        $problems = [];
        $newest = null;

        foreach ($tags as $tag) {
            if (preg_match('/^v(\d+\.\d+\.\d+)$/', $tag, $match) === 1 && ($newest === null || version_compare($match[1], $newest, '>'))) {
                $newest = $match[1];
            }
        }

        if ($newest !== null && version_compare($newest, $pinned, '>')) {
            $problems[] = \sprintf('ngtcp2 %1$s is out and %2$s is vendored. Run php tools/bin/ngtcp2 update %1$s, then build and test the extension.', $newest, $pinned);
        }

        foreach ($advisories as $advisory) {
            preg_match_all('/\d+\.\d+\.\d+/', $advisory['patched'], $found);
            $fixed = null;

            foreach ($found[0] as $version) {
                if ($fixed === null || version_compare($version, $fixed, '>')) {
                    $fixed = $version;
                }
            }

            if ($fixed === null) {
                $problems[] = \sprintf('Advisory %s names no fixed version this check can read ("%s"). Read it and decide whether the vendored ngtcp2 %s must be updated.', $advisory['id'], $advisory['patched'], $pinned);
            } elseif (version_compare($fixed, $pinned, '>')) {
                $problems[] = \sprintf('Advisory %1$s affects the vendored ngtcp2 %2$s; it is fixed in %3$s. Run php tools/bin/ngtcp2 update %3$s.', $advisory['id'], $pinned, $fixed);
            }
        }

        return $problems;
    }

    /** @return list<string> */
    public static function tags(string $output): array
    {
        return array_values(array_filter(array_map(trim(...), explode("\n", $output)), static fn(string $tag): bool => $tag !== ''));
    }

    /** @return list<array{id: string, patched: string}> */
    public static function advisories(mixed $pages): array
    {
        if (!\is_array($pages) || !array_is_list($pages)) {
            throw new RuntimeException('The ngtcp2 security advisories payload is not a list of pages. Check that gh api --paginate --slurp answered with the advisories.');
        }

        $advisories = [];

        foreach ($pages as $number => $page) {
            if (!\is_array($page) || !array_is_list($page)) {
                throw new RuntimeException(\sprintf('In the ngtcp2 security advisories, page %d is not a list of advisories. Check that gh api answered with the advisories.', $number));
            }

            foreach ($page as $index => $entry) {
                if (!\is_array($entry)) {
                    throw new RuntimeException(\sprintf('In the ngtcp2 security advisories, entry %d of page %d is not an object. Check that gh api answered with the advisories.', $index, $number));
                }

                $id = $entry['ghsa_id'] ?? null;

                if (!\is_string($id)) {
                    throw new RuntimeException(\sprintf('In the ngtcp2 security advisories, entry %d of page %d has no ghsa_id. Check that gh api answered with the advisories.', $index, $number));
                }

                $vulnerabilities = $entry['vulnerabilities'] ?? null;

                if (!\is_array($vulnerabilities) || !array_is_list($vulnerabilities)) {
                    throw new RuntimeException(\sprintf('Advisory %s has no list of vulnerabilities. Read it on GitHub and decide whether the vendored ngtcp2 is affected.', $id));
                }

                if ($vulnerabilities === []) {
                    $advisories[] = ['id' => $id, 'patched' => ''];
                }

                foreach ($vulnerabilities as $vulnerability) {
                    if (!\is_array($vulnerability)) {
                        throw new RuntimeException(\sprintf('Advisory %s lists a vulnerability that is not an object. Read it on GitHub and decide whether the vendored ngtcp2 is affected.', $id));
                    }

                    $patched = $vulnerability['patched_versions'] ?? '';

                    if (!\is_string($patched)) {
                        throw new RuntimeException(\sprintf('Advisory %s has a patched_versions that is not a string. Read it on GitHub and decide whether the vendored ngtcp2 is affected.', $id));
                    }

                    $advisories[] = ['id' => $id, 'patched' => $patched];
                }
            }
        }

        return $advisories;
    }
}
