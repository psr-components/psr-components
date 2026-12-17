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
