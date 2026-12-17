<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\Markdown;

it('finds headings at one level outside code fences', function (): void {
    $markdown = implode("\n", [
        '# Title',
        '',
        '## Installation',
        '',
        '```bash',
        '# not a heading',
        '## not a heading either',
        '```',
        '',
        '~~~',
        '## hidden by tildes',
        '~~~',
        '',
        '## Next steps ##',
        '### Deeper',
        '##No space',
    ]);

    expect(Markdown::headings($markdown, 2))->toBe(['Installation', 'Next steps'])
        ->and(Markdown::headings($markdown, 1))->toBe(['Title'])
        ->and(Markdown::headings($markdown, 3))->toBe(['Deeper']);
});

it('keeps the original line numbers of lines outside fences', function (): void {
    $markdown = "one\n```php\ncode\n```\nfive\n";

    expect(Markdown::lines($markdown))->toBe([1 => 'one', 5 => 'five', 6 => '']);
});

it('closes a fence only with the same character and at least the same length', function (): void {
    $markdown = "````\n```\n~~~~\nstill code\n````\nafter\n";

    expect(Markdown::lines($markdown))->toBe([6 => 'after', 7 => '']);
});

it('recognises fences indented in list items and inside blockquotes', function (): void {
    $markdown = "1. Step\n\n    ```php\n    # not a heading\n    ```\n\n> ```\n> # not a heading\n> ```\n## Real\n";

    expect(Markdown::lines($markdown))->toBe([1 => '1. Step', 2 => '', 6 => '', 10 => '## Real', 11 => '']);
});

it('hides everything after an unclosed fence', function (): void {
    expect(Markdown::lines("before\n```\n## hidden\n"))->toBe([1 => 'before']);
});
