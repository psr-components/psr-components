<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Ngtcp2;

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
            if (preg_match('/^\d+\.\d+\.\d+$/', $advisory['patched']) === 1 && version_compare($advisory['patched'], $pinned, '>')) {
                $problems[] = \sprintf('Advisory %1$s affects the vendored ngtcp2 %2$s; it is fixed in %3$s. Run php tools/bin/ngtcp2 update %3$s.', $advisory['id'], $pinned, $advisory['patched']);
            }
        }

        return $problems;
    }
}
