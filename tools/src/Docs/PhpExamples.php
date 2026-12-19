<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

final class PhpExamples
{
    /**
     * @return array<array-key, string>
     */
    public static function fromMarkdown(string $path): array
    {
        $examples = [];
        $start = null;
        $code = '';

        foreach (explode("\n", (string) file_get_contents($path)) as $index => $line) {
            if (null === $start) {
                if ('```php' === rtrim($line)) {
                    $start = $index + 1;
                    $code = '';
                }

                continue;
            }

            if ('```' === rtrim($line)) {
                $examples["{$path}:{$start}"] = str_starts_with($code, '<?php') ? $code : "<?php\n" . $code;
                $start = null;

                continue;
            }

            $code .= $line . "\n";
        }

        return $examples;
    }
}
