<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Tests\Http1\Corpus;
use Random\Engine\Mt19937;
use Random\Randomizer;

it('either parses or rejects mutated responses, and never fails another way', function (): void {
    $random = new Randomizer(new Mt19937(20_261_217));
    $seeds = array_values(Corpus::accepted());
    $outcomes = ['parsed' => 0, 'rejected' => 0];

    for ($case = 0; $case < 2_000; ++$case) {
        $bytes = $seeds[$random->getInt(0, count($seeds) - 1)];

        for ($m = $random->getInt(1, 4); $m > 0; --$m) {
            $bytes = mutate($random, $bytes);
        }

        try {
            Corpus::parse($bytes);
            ++$outcomes['parsed'];
        } catch (Malformed) {
            ++$outcomes['rejected'];
        } catch (Throwable $error) {
            throw new RuntimeException(sprintf('Case %d (seed 20261217) failed with %s: %s; input %s', $case, $error::class, $error->getMessage(), json_encode(bin2hex($bytes))), 0, $error);
        }
    }

    expect($outcomes['parsed'] + $outcomes['rejected'])->toBe(2_000)
        ->and($outcomes['rejected'])->toBeGreaterThan(0)
        ->and($outcomes['parsed'])->toBeGreaterThan(0);
});

function mutate(Randomizer $random, string $bytes): string
{
    $length = strlen($bytes);
    $at = $random->getInt(0, max(0, $length - 1));

    return match ($random->getInt(0, 3)) {
        0 => substr_replace($bytes, chr($random->getInt(0, 255)), $at, 1),
        1 => substr_replace($bytes, '', $at, $random->getInt(1, 8)),
        2 => substr_replace($bytes, substr($bytes, $at, $random->getInt(1, 8)), $at, 0),
        default => substr_replace($bytes, ["\r", "\n", "\0", "\xff", "\r\n"][$random->getInt(0, 4)], $at, 0),
    };
}
