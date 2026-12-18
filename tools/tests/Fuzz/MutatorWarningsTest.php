<?php

declare(strict_types=1);

use PsrComponents\Tools\Fuzz\MutatorWarnings;

it('drops warnings from php-fuzzer\'s mutator and passes every other one on', function (): void {
    $seen = [];
    set_error_handler(static function (int $level, string $message) use (&$seen): bool {
        $seen[] = $message;

        return true;
    });
    MutatorWarnings::ignore();
    $handler = set_error_handler(null);
    restore_error_handler();
    restore_error_handler();
    restore_error_handler();

    expect($handler)->toBeCallable()
        ->and($handler(E_WARNING, 'The float is not representable as an int', '/work/vendor/nikic/php-fuzzer/src/Mutation/Mutator.php', 201))->toBeTrue()
        ->and($handler(E_WARNING, 'Undefined array key 3', '/work/packages/http-client/src/Internal/Http2/Frames.php', 40))->toBeTrue()
        ->and($seen)->toBe(['Undefined array key 3']);
});

it('reports other warnings as unhandled when nothing handled them before', function (): void {
    set_error_handler(null);
    MutatorWarnings::ignore();
    $handler = set_error_handler(null);
    restore_error_handler();
    restore_error_handler();
    restore_error_handler();

    expect($handler)->toBeCallable()
        ->and($handler(E_WARNING, 'Undefined array key 3', '/work/packages/http-client/src/Internal/Http2/Frames.php', 40))->toBeFalse();
});
