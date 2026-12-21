<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Tests\Support\Quic\Containers;

it('reads all of a command\'s output when it writes more to stderr than a pipe holds', function (): void {
    [$code, $output] = Containers::run(['sh', '-c', 'echo first; head -c 200000 /dev/zero >&2; echo done']);

    expect($code)->toBe(0)
        ->and(\strlen($output))->toBe(6 + 200_000 + 5)
        ->and(str_starts_with($output, "first\n"))->toBeTrue()
        ->and(str_ends_with($output, "done\n"))->toBeTrue();
});
