<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Quietly;

it('returns what the call returned and the first warning it raised', function (): void {
    expect(Quietly::run(static function (): string {
        trigger_error('first', E_USER_WARNING);
        trigger_error('second', E_USER_WARNING);

        return 'done';
    }))->toBe(['done', 'first'])
        ->and(Quietly::run(static fn(): int => 1))->toBe([1, null]);
});

it('keeps the warnings of a call and of a call nested in it apart', function (): void {
    expect(Quietly::run(static function (): ?string {
        trigger_error('outer', E_USER_WARNING);

        return Quietly::run(static fn(): bool => trigger_error('inner', E_USER_WARNING))[1];
    }))->toBe(['inner', 'outer'])
        ->and(Quietly::run(static function (): ?string {
            $inner = Quietly::run(static fn(): bool => trigger_error('inner', E_USER_WARNING))[1];
            trigger_error('outer', E_USER_WARNING);

            return $inner;
        }))->toBe(['inner', 'outer'])
        ->and(Quietly::run(static fn(): ?string => Quietly::run(static fn(): bool => trigger_error('inner', E_USER_WARNING))[1]))->toBe(['inner', null]);
});

it('puts back the error handler it replaced, even when the call throws', function (): void {
    $seen = [];
    set_error_handler(static function (int $level, string $message) use (&$seen): bool {
        $seen[] = $message;

        return true;
    });

    try {
        Quietly::run(static fn(): bool => trigger_error('hidden', E_USER_WARNING));

        try {
            Quietly::run(static fn(): never => throw new RuntimeException('the call failed'));
        } catch (RuntimeException) {
        }

        trigger_error('seen', E_USER_WARNING);
    } finally {
        restore_error_handler();
    }

    expect($seen)->toBe(['seen'])
        ->and(Quietly::run(static fn(): int => 1))->toBe([1, null]);
});
