<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\Uri;
use PsrComponents\Link\Exceptions\InvalidBaseUri;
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

it('stops at an unterminated quote', function (string $header): void {
    expect(summary(Links::from($header)))->toBe([['/a', ['next'], []]]);
})->with([
    'in a parameter' => ['</a>; rel=next, </b>; rel=prev; title="never closed, </c>; rel=last'],
    'after an escape' => ['</a>; rel=next, </b>; rel=prev; title="ends in \\'],
    'in a skipped value' => ['</a>; rel=next, broken "never closed, </c>; rel=last'],
]);

it('ignores empty parameters', function (): void {
    expect(summary(Links::from('</a>;; rel=next; ; type=text/html;, </b>; rel=last;')))
        ->toBe([['/a', ['next'], ['type' => 'text/html']], ['/b', ['last'], []]]);
});

it('never throws and stays linear on hostile input', function (string $input): void {
    $start = hrtime(true);
    $links = Links::from($input);

    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(50.0)
        ->and($links)->toBeInstanceOf(Links::class);
})->with([
    'opening brackets' => [str_repeat('<', 100_000)],
    'quotes' => [str_repeat('"', 100_000)],
    'commas' => [str_repeat(',', 100_000)],
    'semicolons' => [str_repeat(';', 100_000)],
    'empty hrefs' => [str_repeat('<>', 50_000)],
    'parameters' => ['</a>' . str_repeat('; a', 33_000)],
    'escapes' => ['</a>; rel=next; title="' . str_repeat('\\', 100_000)],
    'nested brackets' => [str_repeat('<a', 50_000) . '>'],
    'line breaks' => [str_repeat("</a>; rel=\"x\r\n\", ", 5_000)],
]);

it('resolves relative hrefs against a base', function (): void {
    expect(Links::from('<../c>; rel=next', 'https://example.com/a/b/page')->href('next'))->toBe('https://example.com/a/c')
        ->and(Links::from('<?page=2>; rel=next', new Uri('https://api.example.com/items?page=1'))->href('next'))->toBe('https://api.example.com/items?page=2')
        ->and(Links::from('</x>; rel=next; anchor="#a"', 'https://example.com/a')->first('next')?->getAttributes())->toBe(['anchor' => '#a']);
});

it('rejects a base without a scheme', function (string $base): void {
    expect(fn() => Links::from('</a>; rel=next', $base))->toThrow(InvalidBaseUri::class, $base);
})->with(['/relative', 'example.com', '']);
