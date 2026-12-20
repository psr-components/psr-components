<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Exceptions\InvalidUri;
use PsrComponents\Http\Message\Uri;

it('accepts an empty URI', function (): void {
    expect((string) new Uri(''))->toBe('')
        ->and(new Uri()->getPath())->toBe('');
});

it('percent-encodes characters a URI can never contain', function (): void {
    $uri = new Uri('https://example.com/a b?q=a b#x y');

    expect($uri->getPath())->toBe('/a%20b')
        ->and($uri->getQuery())->toBe('q=a%20b')
        ->and($uri->getFragment())->toBe('x%20y');
});

it('rejects what cannot be parsed', function (string $uri): void {
    expect(fn() => new Uri($uri))->toThrow(InvalidUri::class, "Cannot parse \"{$uri}\" as a URI; check its scheme, host and port against RFC 3986.");
})->with(['http://h:port/', '1http:x', 'http://exa mple.com/', 'http://[::1/']);

it('exposes the rejected value and component', function (): void {
    try {
        (void) new Uri('http://h')->withPort(70000);
    } catch (InvalidUri $exception) {
        expect($exception->value)->toBe('70000')->and($exception->component)->toBe('port');
    }

    try {
        new Uri('http://h:x');
    } catch (InvalidUri $exception) {
        expect($exception->value)->toBe('http://h:x')->and($exception->component)->toBe('URI');
    }
});

it('reduces leading slashes in getPath() but not in the string', function (): void {
    $uri = new Uri('http://example.org//valid///path');

    expect($uri->getPath())->toBe('/valid///path')
        ->and((string) $uri)->toBe('http://example.org//valid///path');
});

it('keeps the empty authority of a file URI', function (): void {
    expect((string) new Uri('file:///etc/hosts'))->toBe('file:///etc/hosts');
});

it('lowercases the scheme and host but keeps the path as written', function (): void {
    $uri = new Uri('HTTPS://Example.COM:443/a/../b%7e?q=a%20b');

    expect($uri->getScheme())->toBe('https')
        ->and($uri->getHost())->toBe('example.com')
        ->and($uri->getPort())->toBeNull()
        ->and($uri->getPath())->toBe('/a/../b%7e')
        ->and($uri->getQuery())->toBe('q=a%20b')
        ->and((string) $uri)->toBe('https://example.com/a/../b%7e?q=a%20b');
});

it('keeps a non-default port', function (): void {
    $uri = new Uri('http://user:pass@example.com:8080/x#top');

    expect($uri->getPort())->toBe(8080)
        ->and($uri->getAuthority())->toBe('user:pass@example.com:8080')
        ->and($uri->getUserInfo())->toBe('user:pass')
        ->and($uri->getFragment())->toBe('top')
        ->and((string) $uri)->toBe('http://user:pass@example.com:8080/x#top');
});

it('drops the default port of ws and wss', function (string $uri): void {
    expect(new Uri($uri)->getPort())->toBeNull();
})->with(['ws://h:80/', 'wss://h:443/']);

it('prefixes a rootless path when there is an authority', function (): void {
    expect((string) new Uri('http://h')->withPath('foo'))->toBe('http://h/foo');
});

it('reduces leading slashes when there is no authority', function (): void {
    expect((string) new Uri('')->withPath('//foo'))->toBe('/foo');
});

it('keeps IPv6 brackets', function (): void {
    $uri = new Uri('http://[::1]:8080/');

    expect($uri->getHost())->toBe('[::1]')
        ->and($uri->getAuthority())->toBe('[::1]:8080');
});

it('percent-encodes what a component does not allow, without double-encoding', function (): void {
    $uri = new Uri('http://h');

    expect($uri->withPath('/a b/%20')->getPath())->toBe('/a%20b/%20')
        ->and($uri->withQuery('q=a b&c=%2F')->getQuery())->toBe('q=a%20b&c=%2F')
        ->and($uri->withFragment('a b#c')->getFragment())->toBe('a%20b%23c')
        ->and($uri->withUserInfo('us er:x', 'p@ss:w')->getUserInfo())->toBe('us%20er%3Ax:p%40ss:w')
        ->and($uri->withPath('/50%')->getPath())->toBe('/50%25');
});

it('validates ports, schemes and hosts', function (Closure $change, string $message): void {
    expect(fn() => $change(new Uri('http://h')))->toThrow(InvalidUri::class, $message);
})->with([
    'port too large' => [fn(Uri $uri) => $uri->withPort(65536), '"65536" is not a valid port: use a number from 0 to 65535.'],
    'negative port' => [fn(Uri $uri) => $uri->withPort(-1), '"-1" is not a valid port: use a number from 0 to 65535.'],
    'scheme with a space' => [fn(Uri $uri) => $uri->withScheme('ht tp'), '"ht tp" is not a valid scheme: use a letter followed by letters, digits, "+", "-" or ".".'],
    'host with a slash' => [fn(Uri $uri) => $uri->withHost('a/b'), '"a/b" is not a valid host: use a registered name, an IPv4 address or a bracketed IPv6 address.'],
]);

it('never changes the original', function (): void {
    $uri = new Uri('http://h/p?q#f');
    (void) $uri->withScheme('https')->withHost('x')->withPort(1)->withPath('/n')->withQuery('n')->withFragment('n')->withUserInfo('u');

    expect((string) $uri)->toBe('http://h/p?q#f');
});

it('clears components with empty values', function (): void {
    $uri = new Uri('https://u:p@h:81/p?q#f')->withUserInfo('')->withPort(null)->withQuery('')->withFragment('')->withScheme('')->withHost('');

    expect((string) $uri)->toBe('/p');
});

it('keeps a relative path with a colon from reading as a scheme', function (): void {
    $uri = new Uri('')->withPath('javascript:alert(1)');

    expect((string) $uri)->toBe('./javascript:alert(1)')
        ->and(new Uri((string) $uri)->getScheme())->toBe('');
});

it('rejects an out-of-range port in the constructor too', function (): void {
    expect(fn() => new Uri('http://h:99999/'))->toThrow(InvalidUri::class, '"99999" is not a valid port: use a number from 0 to 65535.');
});

it('keeps credentials out of the exception message', function (): void {
    try {
        new Uri('http://admin:hunter2@h:x/');
    } catch (InvalidUri $exception) {
        expect($exception->getMessage())->toBe('Cannot parse "http://***@h:x/" as a URI; check its scheme, host and port against RFC 3986.')
            ->and($exception->value)->toBe('http://admin:hunter2@h:x/');
    }
});

it('accepts brackets in the path and query and a second hash in the fragment', function (string $uri, string $string): void {
    expect((string) new Uri($uri))->toBe($string);
})->with([
    'array query' => ['http://example.com/?a[]=1&filter[x]=2', 'http://example.com/?a%5B%5D=1&filter%5Bx%5D=2'],
    'brackets in the path' => ['http://example.com/a[0]', 'http://example.com/a%5B0%5D'],
    'second hash' => ['http://example.com/#a#b', 'http://example.com/#a%23b'],
    'IPv6 host with a bracketed query' => ['http://[::1]:8080/?a[]=1', 'http://[::1]:8080/?a%5B%5D=1'],
]);

it('rejects a scheme with a trailing newline', function (): void {
    expect(fn() => new Uri('http://h')->withScheme("http\n"))->toThrow(InvalidUri::class);
});

it('escapes control characters in its messages', function (): void {
    expect(fn() => new Uri('http://h')->withHost("evil\x1b[31m"))->toThrow(InvalidUri::class, '"evil\033[31m" is not a valid host')
        ->and(fn() => new Uri("http://h:x/\n"))->toThrow(InvalidUri::class, 'Cannot parse "http://h:x/\n" as a URI');
});

it('tells you to convert an international domain name to ASCII', function (Closure $make, string $host): void {
    expect($make)->toThrow(InvalidUri::class, "\"{$host}\" is not a valid host: convert an international domain name to its ASCII form with idn_to_ascii() first");
})->with([
    'raw in the constructor' => [fn() => new Uri('http://café.example/'), 'caf%c3%a9.example'],
    'encoded in the constructor' => [fn() => new Uri('http://caf%C3%A9.example/'), 'caf%c3%a9.example'],
    'raw in withHost' => [fn() => new Uri()->withHost('café.example'), 'café.example'],
    'encoded in withHost' => [fn() => new Uri()->withHost('caf%C3%A9.example'), 'caf%c3%a9.example'],
]);

it('accepts an international domain name in its ASCII form', function (): void {
    expect(new Uri('http://xn--caf-dma.example/')->getHost())->toBe('xn--caf-dma.example');
});

it('rejects a percent-encoded ASCII host in withHost', function (string $host): void {
    expect(fn() => new Uri()->withHost($host))->toThrow(InvalidUri::class, "\"{$host}\" is not a valid host: use a registered name, an IPv4 address or a bracketed IPv6 address.");
})->with(['a%2fb.example', 'evil%2ecom', 'a%00b']);

it('rejects a web URI whose authority has no host', function (string $uri): void {
    expect(fn() => new Uri($uri))->toThrow(InvalidUri::class, "Cannot parse \"{$uri}\" as a URI; check its scheme, host and port against RFC 3986.");
})->with(['http://', 'http:///x', 'https://:443/x', 'ws://:80/', 'WSS:///']);

it('keeps accepting an empty host where the scheme allows one', function (): void {
    expect((string) new Uri('file:///etc/hosts'))->toBe('file:///etc/hosts')
        ->and((string) new Uri('foo:///x'))->toBe('foo:/x')
        ->and(new Uri('http:/x')->getPath())->toBe('/x');
});

it('survives serialization and checks what it unserializes', function (): void {
    $uri = new Uri('https://user:pass@example.com:8443/a%20b?q=1#top');
    $copy = unserialize(serialize($uri));
    $tampered = static fn(string $from, string $to): string => str_replace(sprintf('s:%d:"%s"', strlen($from), $from), sprintf('s:%d:"%s"', strlen($to), $to), serialize($uri));

    expect($copy)->toEqual($uri)
        ->and((string) $copy)->toBe((string) $uri)
        ->and(fn(): mixed => unserialize($tampered('example.com', "example.com\r\nX: 1")))->toThrow(InvalidUri::class)
        ->and(fn(): mixed => unserialize($tampered('https', 'ht tp')))->toThrow(InvalidUri::class)
        ->and(fn(): mixed => unserialize(str_replace('i:8443;', 'i:70000;', serialize($uri))))->toThrow(InvalidUri::class)
        ->and(unserialize($tampered('/a%20b', '/a b'))->getPath())->toBe('/a%20b')
        ->and(fn(): mixed => unserialize('O:' . strlen(Uri::class) . ':"' . Uri::class . '":0:{}'))->toThrow(Error::class, 'Invalid serialization data for PsrComponents\Http\Message\Uri object')
        ->and(fn(): mixed => unserialize(str_replace('i:8443;', 's:4:"8443";', serialize($uri))))->toThrow(Error::class, 'Invalid serialization data');
});

it('reads each component of a URI exactly as written', function (string $uri, string $string, string $scheme, string $userInfo, string $host, ?int $port, string $path, string $query, string $fragment): void {
    $parsed = new Uri($uri);

    expect([(string) $parsed, $parsed->getScheme(), $parsed->getUserInfo(), $parsed->getHost(), $parsed->getPort(), $parsed->getPath(), $parsed->getQuery(), $parsed->getFragment()])
        ->toBe([$string, $scheme, $userInfo, $host, $port, $path, $query, $fragment])
        ->and(unserialize(serialize($parsed)))->toEqual($parsed);
})->with([
    ['https://h:', 'https://h', 'https', '', 'h', null, '', '', ''],
    ['https://h?', 'https://h', 'https', '', 'h', null, '', '', ''],
    ['https://h#', 'https://h', 'https', '', 'h', null, '', '', ''],
    ['https://h/?#', 'https://h/', 'https', '', 'h', null, '/', '', ''],
    ['HTTP://EXAMPLE.com:08080//a?b#c', 'http://example.com:8080//a?b#c', 'http', '', 'example.com', 8080, '/a', 'b', 'c'],
    ['https://h:00080/', 'https://h:80/', 'https', '', 'h', 80, '/', '', ''],
    ['https://h:0/', 'https://h:0/', 'https', '', 'h', 0, '/', '', ''],
    ['https://u:p@h/', 'https://u:p@h/', 'https', 'u:p', 'h', null, '/', '', ''],
    ['https://@h', 'https://h', 'https', '', 'h', null, '', '', ''],
    ['https://u%zz@h/', 'https://u%25zz@h/', 'https', 'u%25zz', 'h', null, '/', '', ''],
    ['https://u%41:p%3A@h/', 'https://u%41:p%3A@h/', 'https', 'u%41:p%3A', 'h', null, '/', '', ''],
    ['https://h/%2f%zz', 'https://h/%2f%25zz', 'https', '', 'h', null, '/%2f%25zz', '', ''],
    ['https://h/a%2', 'https://h/a%252', 'https', '', 'h', null, '/a%252', '', ''],
    ['https://h/a b?c d#e f', 'https://h/a%20b?c%20d#e%20f', 'https', '', 'h', null, '/a%20b', 'c%20d', 'e%20f'],
    ['a+b-c.d://x', 'a+b-c.d://x', 'a+b-c.d', '', 'x', null, '', '', ''],
    ['https://[::1]/', 'https://[::1]/', 'https', '', '[::1]', null, '/', '', ''],
    ['https://[::1]:8080/a', 'https://[::1]:8080/a', 'https', '', '[::1]', 8080, '/a', '', ''],
    ['ws://h:80/', 'ws://h/', 'ws', '', 'h', null, '/', '', ''],
    ['wss://h:443/', 'wss://h/', 'wss', '', 'h', null, '/', '', ''],
    ['foo://h:80/', 'foo://h:80/', 'foo', '', 'h', 80, '/', '', ''],
    ['https://h/%7E?q=hello%20world#f%2F', 'https://h/%7E?q=hello%20world#f%2F', 'https', '', 'h', null, '/%7E', 'q=hello%20world', 'f%2F'],
    ['http://1.2.3.4:65535/p:a@b?q/?#f/?', 'http://1.2.3.4:65535/p:a@b?q/?#f/?', 'http', '', '1.2.3.4', 65535, '/p:a@b', 'q/?', 'f/?'],
    ['https://user:pass@example.com:8443/path/to/resource?query=1&b=2#frag', 'https://user:pass@example.com:8443/path/to/resource?query=1&b=2#frag', 'https', 'user:pass', 'example.com', 8443, '/path/to/resource', 'query=1&b=2', 'frag'],
    ['https://h/\'()*+,;=!$&~-._:@', 'https://h/\'()*+,;=!$&~-._:@', 'https', '', 'h', null, '/\'()*+,;=!$&~-._:@', '', ''],
    ['https://h/?a?b#c?d#e', 'https://h/?a?b#c?d%23e', 'https', '', 'h', null, '/', 'a?b', 'c?d%23e'],
    ["https://h/caf\xC3\xA9", 'https://h/caf%C3%A9', 'https', '', 'h', null, '/caf%C3%A9', '', ''],
    ["https://h/\t", 'https://h/%09', 'https', '', 'h', null, '/%09', '', ''],
    ['https:/h', 'https:/h', 'https', '', '', null, '/h', '', ''],
    ['HTTPS://H', 'https://h', 'https', '', 'h', null, '', '', ''],
    ['https://h.:8080', 'https://h.:8080', 'https', '', 'h.', 8080, '', '', ''],
    ['https://-h_.~!$&\'()*+,;=/', 'https://-h_.~!$&\'()*+,;=/', 'https', '', '-h_.~!$&\'()*+,;=', null, '/', '', ''],
    ['h://x#', 'h://x', 'h', '', 'x', null, '', '', ''],
]);

it('rejects a malformed URI whichever way it is written', function (string $uri, string $message): void {
    expect(fn() => new Uri($uri))->toThrow(InvalidUri::class, $message);
})->with([
    ['https://h:99999/', '"99999" is not a valid port: use a number from 0 to 65535.'],
    ['https://h:65536/', '"65536" is not a valid port: use a number from 0 to 65535.'],
    ['https://h:123456/', '"123456" is not a valid port: use a number from 0 to 65535.'],
    ['https://u@p@h/', 'Cannot parse "https://***@h/" as a URI; check its scheme, host and port against RFC 3986.'],
    ['https://ex%41mple.com', 'Cannot parse "https://ex%41mple.com" as a URI; check its scheme, host and port against RFC 3986.'],
    ['http:///x', 'Cannot parse "http:///x" as a URI; check its scheme, host and port against RFC 3986.'],
    ['https://', 'Cannot parse "https://" as a URI; check its scheme, host and port against RFC 3986.'],
    ["https://h\xC3\xA9.test/", '"h%c3%a9.test" is not a valid host: convert an international domain name to its ASCII form with idn_to_ascii() first.'],
]);
