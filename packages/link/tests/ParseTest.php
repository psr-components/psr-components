<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\Uri;
use PsrComponents\Link\Exceptions\InvalidBaseUri;
use PsrComponents\Link\Internal\Normal;
use PsrComponents\Link\Internal\Parser;
use PsrComponents\Link\Links;

function summary(Links $links): array
{
    return array_map(static fn($link): array => [$link->getHref(), $link->getRels(), $link->getAttributes()], $links->getLinks());
}

it('parses the RFC 8288 examples', function (): void {
    expect(summary(Links::from('<http://example.com/TheBook/chapter2>; rel="previous"; title="previous chapter"')))
        ->toBe([['http://example.com/TheBook/chapter2', ['previous'], ['title' => 'previous chapter']]])
        ->and(summary(Links::from('</>; rel="http://example.net/foo"')))->toBe([['/', ['http://example.net/foo'], []]])
        ->and(summary(Links::from('</terms>; rel="copyright"; anchor="#foo"')))->toBe([['/terms', ['copyright'], ['anchor' => '#foo']]])
        ->and(summary(Links::from("</TheBook/chapter2>; rel=\"previous\"; title*=UTF-8'de'letztes%20Kapitel, </TheBook/chapter4>; rel=\"next\"; title*=UTF-8'de'n%c3%a4chstes%20Kapitel")))
        ->toBe([['/TheBook/chapter2', ['previous'], ['title' => 'letztes Kapitel']], ['/TheBook/chapter4', ['next'], ['title' => 'nächstes Kapitel']]])
        ->and(summary(Links::from('<http://example.org/>; rel="start http://example.net/relation/other"')))
        ->toBe([['http://example.org/', ['start', 'http://example.net/relation/other'], []]]);
});

it('parses a GitHub pagination header and reads next', function (): void {
    $links = Links::from('<https://api.github.com/repositories/1300192/issues?page=2>; rel="prev", <https://api.github.com/repositories/1300192/issues?page=4>; rel="next", <https://api.github.com/repositories/1300192/issues?page=515>; rel="last", <https://api.github.com/repositories/1300192/issues?page=1>; rel="first"');

    expect($links)->toHaveCount(4)
        ->and($links->href('next'))->toBe('https://api.github.com/repositories/1300192/issues?page=4')
        ->and($links->href('first'))->toBe('https://api.github.com/repositories/1300192/issues?page=1');
});

it('reads every Link header line of a message', function (): void {
    $response = new Response(200)->withAddedHeader('Link', '</a>; rel=next')->withAddedHeader('Link', '</b>; rel=last');

    expect(Links::from($response)->href('last'))->toBe('/b')
        ->and(Links::from(['</a>; rel=next', '</b>; rel=prev'])->href('prev'))->toBe('/b')
        ->and(Links::from(new Response(200))->getLinks())->toBe([]);
});

it('keeps quoted commas and semicolons inside values', function (): void {
    expect(summary(Links::from('</a,b>; rel=next; title="one, two; three \\"four\\" \\\\", </c>; rel=last')))
        ->toBe([['/a,b', ['next'], ['title' => 'one, two; three "four" \\']], ['/c', ['last'], []]]);
});

it('takes only the first rel and keeps rev raw', function (): void {
    expect(summary(Links::from('</a>; rel=next; rel=prev; rev="made author"')))->toBe([['/a', ['next'], ['rev' => 'made author']]]);
});

it('lower-cases parameter names, makes bare ones true, and lists repeats', function (): void {
    expect(summary(Links::from('</a>; REL=Next; Crossorigin; hreflang=en; HREFLANG=de; type = "text/html"')))
        ->toBe([['/a', ['next'], ['crossorigin' => true, 'hreflang' => ['en', 'de'], 'type' => 'text/html']]]);
});

it('prefers a decoded title* and drops an undecodable one', function (): void {
    expect(summary(Links::from("</a>; rel=next; title*=utf-8''%e2%82%ac; title=plain")))->toBe([['/a', ['next'], ['title' => '€']]])
        ->and(summary(Links::from("</a>; rel=next; title=plain; title*=UTF-8''%e2%82%ac")))->toBe([['/a', ['next'], ['title' => '€']]])
        ->and(summary(Links::from("</a>; rel=next; title*=ISO-8859-1'en'%a3; title=plain")))->toBe([['/a', ['next'], ['title' => 'plain']]])
        ->and(summary(Links::from("</a>; rel=next; title*=UTF-8''%ff%fe")))->toBe([['/a', ['next'], []]])
        ->and(summary(Links::from("</a>; rel=next; title*=nonsense")))->toBe([['/a', ['next'], []]])
        ->and(summary(Links::from("</a>; rel=next; title*=UTF-8''%0d%0a")))->toBe([['/a', ['next'], []]]);
});

it('keeps bare parameters beside encoded ones in order', function (): void {
    expect(summary(Links::from("</a>; rel=next; x*=UTF-8''%C3%A9; x; x=plain; x*=UTF-8''%01")))->toBe([['/a', ['next'], ['x' => ['é', true, "\x01"]]]]);
});

it('encodes characters a URI reference cannot hold', function (): void {
    $link = Links::from('<https://x/{id}/a b/é>; rel=item')->first('item');

    expect($link?->getHref())->toBe('https://x/%7Bid%7D/a%20b/%C3%A9')
        ->and($link?->isTemplated())->toBeFalse();
});

it('skips broken link-values and keeps the rest', function (string $broken): void {
    expect(array_map(static fn($link): string => $link->getHref(), Links::from("</first>; rel=a, {$broken}, </last>; rel=c")->getLinks()))
        ->toBe(['/first', '/last']);
})->with([
    'no opening bracket' => ['/broken; rel=b'],
    'no closing bracket' => ['</broken; rel=b'],
    'no rel' => ['</broken>; title=x'],
    'an empty rel' => ['</broken>; rel=""'],
    'a rel with only invalid relations' => ['</broken>; rel="a,b"'],
    'a stray token after the href' => ['</broken> rel=b'],
    'a parameter without a name' => ['</broken>; =b; rel=b'],
]);

it('drops broken parameters and keeps the link', function (): void {
    expect(summary(Links::from("</a>; rel=next; title=\"bad\nvalue\"; type=text/html")))->toBe([['/a', ['next'], ['type' => 'text/html']]])
        ->and(summary(Links::from('</a>; rel="next bad,rel"')))->toBe([['/a', ['next'], []]]);
});

it('skips a link it cannot read up to the next comma outside quotes and stops the line at a quote that never closes', function (string $header, array $hrefs): void {
    expect(array_map(static fn($link): string => $link->getHref(), Links::from($header)->getLinks()))->toBe($hrefs);
})->with([
    'in a parameter' => ['</a>; rel=next, </b>; rel=prev; title="never closed, </c>; rel=last', ['/a']],
    'after an escape' => ['</a>; rel=next, </b>; rel=prev; title="ends in \\', ['/a']],
    'in a skipped value' => ['</a>; rel=next, broken "never closed, </c>; rel=last', ['/a']],
    'with quotes after it' => ['</a>; rel=x; title="open, </b>; rel="next"; title="b", </c>; rel=last', []],
    'balanced quotes hiding a link' => ['</a>; rel=x junk "a, </evil>; rel=next, b", </c>; rel=last', ['/c']],
    'balanced quotes hiding a link after a valid link' => ['</a>; rel=x, </b>; rel=y; t="1" junk "a, </evil>; rel=next, b", </c>; rel=last', ['/a', '/c']],
    'quoted values before an unterminated quote' => ['</a>; rel=r; v=1"; t="p, </b>; rel=next; v=1"; t="q\\"x"; w=2"; t="y, </c>; rel=last; v=1"; t="s', []],
    'in a skipped value with a comma inside' => ['</a>; rel=x junk "a, </b>; rel=next; t="z", </c>; rel=last', []],
]);

it('drops the rest of a line after a stray quote but keeps other lines', function (): void {
    $prev = '<https://api.x/items?page=1>; rel="prev"; title="5" screen"';
    $next = '<https://api.x/items?page=3>; rel="next"';

    expect(Links::from($prev . ', ' . $next)->href('next'))->toBeNull()
        ->and(Links::from([$prev, $next])->href('next'))->toBe('https://api.x/items?page=3')
        ->and(Links::from([$next . ', ' . $prev])->href('next'))->toBe('https://api.x/items?page=3');
});

it('reads headers past the limits of PCRE', function (): void {
    $parameters = Links::from('</a>; rel=next' . str_repeat('; a', 200_000) . ', </b>; rel=last');
    $escaped = Links::from('</a>; rel=next; title="' . str_repeat('\\a', 500_000) . '", </b>; rel=last');
    $broken = Links::from('</a>; rel=next; t="x" y' . str_repeat('"\\"', 300_000) . '", </b>; rel=last');

    expect($parameters->href('last'))->toBe('/b')
        ->and(\count((array) ($parameters->first('next')?->getAttributes()['a'] ?? [])))->toBe(200_000)
        ->and($escaped->href('last'))->toBe('/b')
        ->and($escaped->first('next')?->getAttributes() === ['title' => str_repeat('a', 500_000)])->toBeTrue()
        ->and($broken->href('last'))->toBe('/b');
});

it('reads each header line on its own', function (): void {
    $lines = ['</a>; rel=x; title="oops', '</b>; rel=next'];
    $response = new Response(200)->withHeader('Link', $lines);

    expect(Links::from($lines)->href('next'))->toBe('/b')
        ->and(Links::from($response)->href('next'))->toBe('/b');
});

it('ignores empty parameters', function (): void {
    expect(summary(Links::from('</a>;; rel=next; ; type=text/html;, </b>; rel=last;')))
        ->toBe([['/a', ['next'], ['type' => 'text/html']], ['/b', ['last'], []]]);
});

it('never throws and stays linear on hostile input', function (string $input): void {
    $wellFormed = str_repeat('</a>; rel=next, ', intdiv(\strlen($input), 16) + 1);
    Links::from($wellFormed);
    $start = hrtime(true);
    Links::from($wellFormed);
    $budget = (hrtime(true) - $start) * 10;

    $start = hrtime(true);
    $links = Links::from($input);

    expect(hrtime(true) - $start)->toBeLessThan($budget)
        ->and($links)->toBeInstanceOf(Links::class);
})->with([
    'opening brackets' => [str_repeat('<', 100_000)],
    'quotes' => [str_repeat('"', 100_000)],
    'commas' => [str_repeat(',', 100_000)],
    'semicolons' => [str_repeat(';', 100_000)],
    'empty hrefs' => [str_repeat('<>', 50_000)],
    'parameters' => ['</a>' . str_repeat('; a', 33_000)],
    'parameters then a stray token' => ['</a>; rel=x' . str_repeat('; a=b', 20_000) . ' x, </b>; rel=y'],
    'parameters then an unterminated quote' => ['</a>; rel=x' . str_repeat('; a="b"', 14_000) . '; c="d'],
    'escapes' => ['</a>; rel=next; title="' . str_repeat('\\', 100_000)],
    'nested brackets' => [str_repeat('<a', 50_000) . '>'],
    'line breaks' => [str_repeat("</a>; rel=\"x\r\n\", ", 5_000)],
    'escaped quotes between commas' => ['"' . str_repeat('\\", ', 25_000)],
    'unterminated values' => [str_repeat('</a>; rel=x; t="\\", ', 5_000)],
    'stray quotes' => [str_repeat('<a>"\\", ', 12_000) . '"'],
    'quoted spans' => ['</a>; t="' . str_repeat(', </a>; t=x', 10_000) . '"x'],
    'broken quoted spans' => [str_repeat('</a>; t="x" y, ', 10_000)],
    'quoted values chained to an unterminated quote' => [str_repeat('<a>; v=1"; t="p, ', 6_000)],
]);

it('parses the same with and without the regular-expression fast path', function (string $header): void {
    $key = static fn(array $links): array => array_map(Normal::of(...), $links);

    expect($key(Parser::parse($header, null)))->toBe($key(Parser::parse($header, null, false)))
        ->and($key(Parser::parse($header, 'https://example.com/a/b')))->toBe($key(Parser::parse($header, 'https://example.com/a/b', false)));
})->with([
    'GitHub' => ['<https://api.github.com/x?page=2>; rel="next", <https://api.github.com/x?page=9>; REL=last'],
    'parameters' => ['</a,b>; rel=next; title="one, two; three \\"four\\""; Crossorigin; hreflang=en; HREFLANG=de; type = "text/html"'],
    'extended' => ["</a>; rel=next; title*=UTF-8''%e2%82%ac; title=plain, </b>; rel=prev; title*=bad"],
    'relative' => ['<../c?x=1#f>; rel="next prev"; anchor="#a", <?page=2>; rel=next'],
    'escaped rel' => ['</a>; rel="ne\\xt", </b>; rel=" next  prev "'],
    'encoded' => ['</a b/é/%zz>; rel=item, </ok>; rel=item'],
    'broken' => ['</first>; rel=a, /broken; rel=b, </broken; rel=c, </x> rel=d, </y>; =b; rel=e, </last>; rel=f'],
    'empty parameters' => ['</a>;; rel=next; ; type=text/html;, </b>; rel=last;'],
    'unterminated' => ['</a>; rel=next, </b>; rel=prev; title="never closed, </c>; rel=last; t="x", </d>; rel=y'],
    'stray quote' => ['</a>; rel="prev"; title="5" screen", </b>; rel="next"'],
    'rel only, bare' => ['</a>; rel, </b>; rel=, </c>; rel=""'],
]);

it('resolves relative hrefs against a base', function (): void {
    expect(Links::from('<../c>; rel=next', 'https://example.com/a/b/page')->href('next'))->toBe('https://example.com/a/c')
        ->and(Links::from('<?page=2>; rel=next', new Uri('https://api.example.com/items?page=1'))->href('next'))->toBe('https://api.example.com/items?page=2')
        ->and(Links::from('</x>; rel=next; anchor="#a"', 'https://example.com/a')->first('next')?->getAttributes())->toBe(['anchor' => '#a']);
});

it('rejects a base without a scheme', function (string $base): void {
    expect(fn() => Links::from('</a>; rel=next', $base))->toThrow(InvalidBaseUri::class, $base);
})->with(['/relative', 'example.com', '']);
