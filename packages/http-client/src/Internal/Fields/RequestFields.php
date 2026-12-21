<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Fields;

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Internal\Http1\FramingKind;
use PsrComponents\Http\Client\Internal\Http1\RequestWriter;

/**
 * @internal
 */
final class RequestFields
{
    private const array DROPPED = ['host', 'connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'];

    /** @return list<array{string, string}> */
    public static function build(RequestInterface $request, bool $decompress, ?string $target = null): array
    {
        $codings = array_filter(array_map(static fn(string $coding): string => strtolower(trim($coding)), explode(',', $request->getHeaderLine('Transfer-Encoding'))), static fn(string $coding): bool => $coding !== '' && $coding !== 'chunked');

        if ($codings !== []) {
            throw new RequestError($request, sprintf('the Transfer-Encoding "%s" cannot be sent over HTTP/2 or HTTP/3, which have no transfer codings. Encode the body before sending it, or send it over HTTP/1.1 with http2: Http2::Off and http3: Http3::Off', $request->getHeaderLine('Transfer-Encoding')));
        }

        $fields = [
            [':method', $request->getMethod()],
            [':scheme', strtolower($request->getUri()->getScheme())],
            [':authority', RequestWriter::host($request)],
            [':path', $target ?? RequestWriter::target($request)],
        ];

        foreach ($request->getHeaders() as $name => $values) {
            $name = strtolower((string) $name);

            if (in_array($name, self::DROPPED, true)) {
                continue;
            }

            foreach ($values as $value) {
                if ($name !== 'te' || strcasecmp(trim($value), 'trailers') === 0) {
                    $fields[] = [$name, $name === 'te' ? 'trailers' : $value];
                }
            }
        }

        if (!$request->hasHeader('User-Agent')) {
            $fields[] = ['user-agent', 'psr-components/http-client'];
        }

        if ($decompress && !$request->hasHeader('Accept-Encoding')) {
            $fields[] = ['accept-encoding', 'gzip, deflate'];
        }

        $userInfo = $request->getUri()->getUserInfo();

        if ($userInfo !== '' && !$request->hasHeader('Authorization')) {
            $fields[] = ['authorization', 'Basic ' . base64_encode(rawurldecode($userInfo))];
        }

        $framing = RequestWriter::framing($request);

        if (!$request->hasHeader('Content-Length') && $framing->kind === FramingKind::Length) {
            $fields[] = ['content-length', (string) $framing->length];
        }

        return $fields;
    }
}
