<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

final readonly class Anchors
{
    /**
     * @return list<string>
     */
    public static function of(string $markdown): array
    {
        $anchors = [];
        $seen = [];

        foreach (Markdown::lines($markdown) as $line) {
            if (1 !== preg_match('/^ {0,3}#{1,6}[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/', $line, $matches)) {
                continue;
            }

            $text = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $matches[1]);
            $text = (string) preg_replace_callback(
                '/(`+)(.*?)\1|([^`]+)/',
                static fn(array $parts): string => '' === ($parts[3] ?? '')
                    ? $parts[2]
                    : (string) preg_replace('/(?<![\p{L}\p{N}])_+|_+(?![\p{L}\p{N}])/u', '', str_replace('*', '', $parts[3])),
                $text,
            );
            $slug = str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower($text)));
            $anchor = $slug;

            for ($count = 1; isset($seen[$anchor]); ++$count) {
                $anchor = "{$slug}-{$count}";
            }

            $seen[$anchor] = true;
            $anchors[] = $anchor;
        }

        return $anchors;
    }
}
