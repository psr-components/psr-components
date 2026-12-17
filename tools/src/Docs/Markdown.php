<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

final readonly class Markdown
{
    /**
     * @return array<int, string>
     */
    public static function lines(string $markdown): array
    {
        $lines = [];
        $fence = null;

        foreach (explode("\n", $markdown) as $index => $line) {
            if (null === $fence) {
                if (1 === preg_match('/^[ \t]*(?:>[ \t]*)*(`{3,}|~{3,})/', $line, $matches)) {
                    $fence = $matches[1];

                    continue;
                }

                $lines[$index + 1] = $line;

                continue;
            }

            if (
                1 === preg_match('/^[ \t]*(?:>[ \t]*)*(`{3,}|~{3,})\s*$/', $line, $matches)
                && $matches[1][0] === $fence[0]
                && strlen($matches[1]) >= strlen($fence)
            ) {
                $fence = null;
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    public static function headings(string $markdown, int $level): array
    {
        $headings = [];

        foreach (self::lines($markdown) as $line) {
            if (1 === preg_match('/^ {0,3}#{' . $level . '}[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/', $line, $matches)) {
                $headings[] = $matches[1];
            }
        }

        return $headings;
    }
}
