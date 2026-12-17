<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\Anchors;

it('slugs headings the way GitHub does', function (): void {
    $markdown = implode("\n", [
        '# psr-components/clock',
        '## `FakeClock::advance()` and DST',
        "### What's new?",
        '## Errors',
        '## Errors',
        '#### See [the guide](guide.md) **now**',
        '```bash',
        '# comment',
        '```',
    ]);

    expect(Anchors::of($markdown))->toBe([
        'psr-componentsclock',
        'fakeclockadvance-and-dst',
        'whats-new',
        'errors',
        'errors-1',
        'see-the-guide-now',
    ]);
});

it('never repeats an anchor, even when a heading already ends in a number', function (): void {
    expect(Anchors::of("## Errors 1\n## Errors\n## Errors\n## Errors\n"))->toBe(['errors-1', 'errors', 'errors-2', 'errors-3']);
});

it('drops emphasis underscores but keeps underscores inside words and code', function (): void {
    expect(Anchors::of("## Using _emphasis_ here\n## The `my_var` option\n## snake_case names\n## __Strong__ start\n"))
        ->toBe(['using-emphasis-here', 'the-my_var-option', 'snake_case-names', 'strong-start']);
});
