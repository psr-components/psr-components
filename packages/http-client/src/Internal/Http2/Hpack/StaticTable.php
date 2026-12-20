<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2\Hpack;

/**
 * @internal
 */
final class StaticTable
{
    /** @var list<array{string, string}> */
    public const array ENTRIES = [
        [':authority', ''],
        [':method', 'GET'],
        [':method', 'POST'],
        [':path', '/'],
        [':path', '/index.html'],
        [':scheme', 'http'],
        [':scheme', 'https'],
        [':status', '200'],
        [':status', '204'],
        [':status', '206'],
        [':status', '304'],
        [':status', '400'],
        [':status', '404'],
        [':status', '500'],
        ['accept-charset', ''],
        ['accept-encoding', 'gzip, deflate'],
        ['accept-language', ''],
        ['accept-ranges', ''],
        ['accept', ''],
        ['access-control-allow-origin', ''],
        ['age', ''],
        ['allow', ''],
        ['authorization', ''],
        ['cache-control', ''],
        ['content-disposition', ''],
        ['content-encoding', ''],
        ['content-language', ''],
        ['content-length', ''],
        ['content-location', ''],
        ['content-range', ''],
        ['content-type', ''],
        ['cookie', ''],
        ['date', ''],
        ['etag', ''],
        ['expect', ''],
        ['expires', ''],
        ['from', ''],
        ['host', ''],
        ['if-match', ''],
        ['if-modified-since', ''],
        ['if-none-match', ''],
        ['if-range', ''],
        ['if-unmodified-since', ''],
        ['last-modified', ''],
        ['link', ''],
        ['location', ''],
        ['max-forwards', ''],
        ['proxy-authenticate', ''],
        ['proxy-authorization', ''],
        ['range', ''],
        ['referer', ''],
        ['refresh', ''],
        ['retry-after', ''],
        ['server', ''],
        ['set-cookie', ''],
        ['strict-transport-security', ''],
        ['transfer-encoding', ''],
        ['user-agent', ''],
        ['vary', ''],
        ['via', ''],
        ['www-authenticate', ''],
    ];

    /** @var array<string, int>|null */
    private static ?array $names = null;

    /** @var array<string, int>|null */
    private static ?array $pairs = null;

    /** @return array{int, bool} */
    public static function find(string $name, string $value): array
    {
        if (self::$names === null || self::$pairs === null) {
            $names = [];
            $pairs = [];

            foreach (self::ENTRIES as $index => [$entryName, $entryValue]) {
                $names[$entryName] ??= $index + 1;
                $pairs[$entryName . "\0" . $entryValue] = $index + 1;
            }

            self::$names = $names;
            self::$pairs = $pairs;
        }

        $pair = self::$pairs[$name . "\0" . $value] ?? null;

        if ($pair !== null) {
            return [$pair, true];
        }

        return [self::$names[$name] ?? 0, false];
    }
}
