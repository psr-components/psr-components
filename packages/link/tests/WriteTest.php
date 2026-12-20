<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Response;
use PsrComponents\Link\Exceptions\LinkNotWritable;
use PsrComponents\Link\Internal\Normal;
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;
use PsrComponents\Link\Tests\Fixtures\ForeignLink;

function notWritable(Links $links): LinkNotWritable
{
    try {
        $links->__toString();
    } catch (LinkNotWritable $caught) {
        return $caught;
    }

    throw new LogicException('Expected LinkNotWritable.');
}

it('writes links, relations and attributes in order', function (): void {
    $links = new Links(
        new Link('https://example.com/a', ['next', 'https://example.com/Rel'], ['title' => 'Chapter "two" \\ end', 'crossorigin' => true, 'nopush' => false, 'hreflang' => ['en', 'de'], 'priority' => 3, 'weight' => 0.5, 'empty' => '']),
        new Link('/b', 'prev', ['title' => 'nächstes Kapitel', 'type' => 'text/html']),
    );

    expect((string) $links)->toBe('<https://example.com/a>; rel="next https://example.com/Rel"; title="Chapter \\"two\\" \\\\ end"; crossorigin; hreflang="en"; hreflang="de"; priority=3; weight=0.5; empty="", </b>; rel="prev"; title*=UTF-8\'\'n%C3%A4chstes%20Kapitel; type="text/html"')
        ->and((string) new Links())->toBe('');
});

it('encodes a list holding a non-ASCII value entirely', function (): void {
    expect((string) new Links(new Link('/', 'next', ['title' => ['plain', 'é', 7]])))
        ->toBe("</>; rel=\"next\"; title*=UTF-8''plain; title*=UTF-8''%C3%A9; title*=UTF-8''7")
        ->and((string) new Links(new Link('/', 'next', ['title' => "tab\there\x01"])))
        ->toBe("</>; rel=\"next\"; title*=UTF-8''tab%09here%01");
});

it('refuses a foreign link with a value that is not finite', function (): void {
    expect(notWritable(new Links(new ForeignLink('/a', ['next'], ['weight' => NAN])))->reason)->toContain('finite');
});

it('writes numeric attribute names and relations', function (): void {
    expect((string) new Links(new Link('/', ['0', '1'], ['1' => 'a', '2' => true])))->toBe('</>; rel="0 1"; 1="a"; 2')
        ->and((string) Links::from('</a>; rel=0; 1=x; 2'))->toBe('</a>; rel="0"; 1="x"; 2');
});

it('round-trips attribute names that differ only in case', function (array $attributes): void {
    $links = new Links(new Link('/', 'next', $attributes));

    expect(array_map(Normal::of(...), Links::from((string) $links)->getLinks()))->toBe(array_map(Normal::of(...), $links->getLinks()));
})->with([
    'encoded first' => [['Title' => 'é', 'title' => 'plain']],
    'encoded second' => [['Title' => 'a', 'title' => 'é']],
    'bare beside encoded' => [['X' => true, 'x' => 'é']],
]);

it('percent-encodes an href that needs it', function (): void {
    expect((string) new Links(new Link('/a b/é/%zz/<x>/%41', 'next')))->toBe('</a%20b/%C3%A9/%25zz/%3Cx%3E/%41>; rel="next"');
});

it('refuses templated links and links without relations', function (Link $link, string $reason): void {
    $exception = notWritable(new Links(new Link('/ok', 'next'), $link));

    expect($exception->link)->toBe($link)
        ->and($exception->getMessage())->toContain($reason);
})->with([
    'templated' => [new Link('/users/{id}', 'item'), 'template'],
    'no relation' => [new Link('/users/7'), 'relation'],
]);

it('checks links from other implementations', function (ForeignLink $link, string $reason): void {
    $exception = notWritable(new Links($link));

    expect($exception->link)->toBe($link)
        ->and($exception->getMessage())->toContain($reason);
})->with([
    'a line break in the href' => [new ForeignLink("/a\r\nSet-Cookie: x", ['next']), 'line break'],
    'an invalid attribute name' => [new ForeignLink('/a', ['next'], ['a b' => 'x']), 'token'],
    'an object value' => [new ForeignLink('/a', ['next'], ['title' => new stdClass()]), 'stdClass'],
    'an invalid relation' => [new ForeignLink('/a', ['a b']), 'relation'],
    'a template it does not report' => [new ForeignLink('/a/{id}', ['next']), 'template'],
]);

it('writes a valid link from another implementation', function (): void {
    expect((string) new Links(new ForeignLink('/a', ['Next'], ['title' => 'A'])))->toBe('</a>; rel="next"; title="A"');
});

it('adds the header to a message and keeps its type', function (): void {
    $response = new Response(200)->withHeader('Link', '</a>; rel="prev"');
    $added = new Links(new Link('/b', 'next'))->addTo($response);
    $empty = new Links();

    expect($added)->toBeInstanceOf(Response::class)
        ->and($added->getHeader('Link'))->toBe(['</a>; rel="prev"', '</b>; rel="next"'])
        ->and($empty->addTo($response))->toBe($response);
});

it('forwards whatever a server sent', function (string $header): void {
    $response = Links::from($header)->addTo(new Response(200));

    expect(Links::from($response)->getLinks())->toHaveCount(count(Links::from($header)));
})->with([
    'GitHub' => ['<https://api.github.com/x?page=2>; rel="next", <https://api.github.com/x?page=9>; rel="last"'],
    'templated-looking' => ['</users/{id}>; rel=item'],
    'non-ASCII everywhere' => ["</é>; rel=\"é next\"; title=\"é\"; title*=UTF-8''%C3%A9"],
    'broken pieces' => ['</a>; rel=x, /broken; rel=y, </b; rel=z, </c>; rel="q"; title="unterminated'],
    'odd parameters' => ['</a>;; rel=next; ; type=text/html; Crossorigin; a=1; A=2; b*=nonsense'],
    'line breaks' => [str_repeat("</a>; rel=\"x\r\n\"; title=\"y\nz\", ", 100)],
]);

it('writes a link without attributes and one mixing plain strings with other types', function (): void {
    expect((string) new Links(new Link('/a', 'next')))->toBe('</a>; rel="next"')
        ->and((string) new Links(new Link('/a', 'next', ['title' => 'A "q"', 'crossorigin' => true, 'nopush' => false, 'priority' => 3, 'weight' => 0.5, 'hreflang' => ['en', 7, true]])))
        ->toBe('</a>; rel="next"; title="A \\"q\\""; crossorigin; priority=3; weight=0.5; hreflang="en"; hreflang=7; hreflang')
        ->and((string) new Links(new Link('/a', 'next', ['priority' => 3, 'title' => 'é', 'type' => 'text/html'])))
        ->toBe("</a>; rel=\"next\"; priority=3; title*=UTF-8''%C3%A9; type=\"text/html\"")
        ->and((string) new Links(new Link('/a', 'next', ['hreflang' => [1, 'é'], 'type' => 'text/html'])))
        ->toBe("</a>; rel=\"next\"; hreflang*=UTF-8''1; hreflang*=UTF-8''%C3%A9; type=\"text/html\"");
});

it('refuses header injection from a link of another implementation', function (ForeignLink $link, string $reason): void {
    expect(notWritable(new Links(new Link('/ok', 'next'), $link))->getMessage())->toContain($reason);
})->with([
    'a CR LF in a value' => [new ForeignLink('/a', ['next'], ['title' => "x\r\nSet-Cookie: y"]), 'line break'],
    'a CR LF in a list value' => [new ForeignLink('/a', ['next'], ['hreflang' => ['en', "x\r\nSet-Cookie: y"]]), 'line break'],
    'a CR LF in a relation' => [new ForeignLink('/a', ["next\r\nSet-Cookie: y"]), 'relation'],
    'a NUL byte in the href' => [new ForeignLink("/a\0", ['next']), 'line break'],
]);
