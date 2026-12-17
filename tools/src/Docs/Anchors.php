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
            $text = str_replace(['`', '*'], '', $text);
            $slug = str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower($text)));
            $count = $seen[$slug] ?? 0;
            $seen[$slug] = $count + 1;
            $anchors[] = 0 === $count ? $slug : "{$slug}-{$count}";
        }

        return $anchors;
    }
}
