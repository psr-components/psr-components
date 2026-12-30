<?php

declare(strict_types=1);

use PsrComponents\Dns\Internal\Text;

it('escapes control and format characters and line and paragraph separators, every byte from 0x80 of text that is not UTF-8, and keeps letters readable', function (string $text, string $shown): void {
    expect(Text::shown($text))->toBe($shown);
})->with([
    'printable ASCII' => ['example.com \\ "quoted"', 'example.com \\ "quoted"'],
    'a line feed, a carriage return and a tab' => ["a\nb\rc\td", 'a\nb\rc\td'],
    'NUL, escape and DEL' => ["\0\e\x7f", '\000\033\177'],
    'letters outside ASCII' => ['bücher.例え.example', 'bücher.例え.example'],
    'C1 controls, here NEL and CSI' => ["a\u{85}b\u{9b}c", 'a\302\205b\302\233c'],
    'a right-to-left override and a left-to-right isolate' => ["a\u{202e}b\u{2066}c", 'a\342\200\256b\342\201\246c'],
    'a zero-width space, a soft hyphen and a byte-order mark' => ["a\u{200b}b\u{ad}c\u{feff}", 'a\342\200\213b\302\255c\357\273\277'],
    'a line separator and a paragraph separator' => ["a\u{2028}b\u{2029}c", 'a\342\200\250b\342\200\251c'],
    'bytes that are not UTF-8' => ["b\xfc\xc3x", 'b\374\303x'],
    'letters outside ASCII beside a byte that is not UTF-8' => ["bü\xff", 'b\303\274\377'],
]);
