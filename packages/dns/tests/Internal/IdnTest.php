<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Internal\Idn;
use PsrComponents\Dns\Internal\Names;

it('says to load ext-intl or pass the xn-- form when there is no converter', function (): void {
    Idn::$converter = false;

    expect(static fn(): string => Names::ascii('bücher.example'))->toThrow(static function (InvalidName $exception): void {
        expect($exception->name)->toBe('bücher.example')
            ->and($exception->getMessage())->toContain('ext-intl')->toContain('xn--');
    });
});

it('converts with UTS 46 non-transitional processing, the bidi and joiner checks and no STD3 rules', function (): void {
    $calls = [];
    Idn::$converter = static function (string $name, int $flags, int $variant) use (&$calls): string {
        $calls[] = [$name, $flags, $variant];

        return 'xn--bcher-kva.example';
    };

    expect(Names::ascii('bücher.example'))->toBe('xn--bcher-kva.example')
        ->and($calls)->toBe([['bücher.example', 28, 1]]);
});

it('drops the trailing dot of the converted name', function (): void {
    Idn::$converter = static fn(string $name): string => 'xn--bcher-kva.example.';

    expect(Names::ascii('bücher.example.'))->toBe('xn--bcher-kva.example');
});

it('refuses a name IDNA cannot write in ASCII', function (): void {
    Idn::$converter = static fn(): false => false;

    expect(static fn(): string => Names::ascii('bücher.example'))->toThrow(InvalidName::class, 'cannot be written in ASCII by IDNA');
});

it('checks what the converter returns', function (): void {
    Idn::$converter = static fn(): string => 'ex ample.com';

    expect(static fn(): string => Names::ascii('bücher.example'))->toThrow(InvalidName::class, 'letters, digits, hyphens and underscores');
});

it('converts with ext-intl', function (string $given, string $ascii): void {
    expect(Names::ascii($given))->toBe($ascii);
})->with([
    ['bücher.example', 'xn--bcher-kva.example'],
    ['bücher.example.', 'xn--bcher-kva.example'],
    ['faß.de', 'xn--fa-hia.de'],
    ['_443._tcp.bücher.example', '_443._tcp.xn--bcher-kva.example'],
])->skip(! function_exists('idn_to_ascii'), 'ext-intl is not loaded');

it('refuses a joiner out of context with ext-intl', function (): void {
    expect(static fn(): string => Names::ascii("a\u{200d}b.example"))->toThrow(InvalidName::class, 'cannot be written in ASCII by IDNA');
})->skip(! function_exists('idn_to_ascii'), 'ext-intl is not loaded');
