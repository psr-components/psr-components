<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Psr\Clock\ClockInterface;
use PsrComponents\Dns\Exceptions\InvalidName;

/** @internal */
final class ResolvConf
{
    /** @param array<string, string> $environment */
    public static function parse(string $text, array $environment, int $port, float|int|null $serverTimeout, ?int $attempts): Config
    {
        $servers = [];
        $search = [];
        $options = [];

        foreach (\explode("\n", $text) as $line) {
            $words = self::words($line);

            if ($words === [] || $words[0][0] === '#' || $words[0][0] === ';') {
                continue;
            }

            $keyword = \array_shift($words);

            if ($keyword === 'nameserver') {
                if (isset($words[0]) && \count($servers) < 3 && Config::ip($words[0])) {
                    $servers[] = [$words[0], $port];
                }
            } elseif ($keyword === 'search' || $keyword === 'domain') {
                $search = $keyword === 'domain' ? \array_slice($words, 0, 1) : $words;
            } elseif ($keyword === 'options') {
                \array_push($options, ...$words);
            }
        }

        $localdomain = \trim($environment['LOCALDOMAIN'] ?? '');

        if ($localdomain !== '') {
            $search = self::words($localdomain);
        }

        \array_push($options, ...self::words($environment['RES_OPTIONS'] ?? ''));

        $ndots = 1;
        $timeout = 5.0;
        $tries = 2;
        $rotate = false;

        foreach ($options as $option) {
            if ($option === 'rotate') {
                $rotate = true;
            } elseif (\preg_match('/^(ndots|timeout|attempts):(\d{1,9})$/', $option, $match) === 1) {
                $value = (int) $match[2];

                if ($match[1] === 'ndots') {
                    $ndots = \min($value, 15);
                } elseif ($value >= 1 && $match[1] === 'timeout') {
                    $timeout = (float) \min($value, 30);
                } elseif ($value >= 1) {
                    $tries = \min($value, 5);
                }
            }
        }

        return new Config(
            $servers === [] ? [['127.0.0.1', $port], ['::1', $port]] : $servers,
            self::names($search),
            $ndots,
            $serverTimeout === null ? $timeout : (float) $serverTimeout,
            $attempts ?? $tries,
            $rotate,
        );
    }

    /** @return Watched<Config> */
    public static function watched(Platform $platform, float|int|null $serverTimeout, ?int $attempts, ClockInterface $clock): Watched
    {
        $environment = $platform->environment;
        $port = $platform->port;

        return new Watched($platform->resolvConf, $clock, static fn(string $text): Config => self::parse($text, $environment, $port, $serverTimeout, $attempts));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $words = \preg_split('/\s+/', \trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : $words;
    }

    /**
     * @param list<string> $entries
     * @return list<string>
     */
    private static function names(array $entries): array
    {
        $names = [];

        foreach ($entries as $entry) {
            try {
                $names[] = Names::ascii($entry);
            } catch (InvalidName) {
            }
        }

        return $names;
    }
}
