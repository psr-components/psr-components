<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use Fiber;
use LogicException;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Http3\Session;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use RuntimeException;

final class H3
{
    /**
     * @param list<array{string, string, string}> $files
     * @return array<string, ?string>
     */
    public static function download(QuicConnection $quic, string $authority, array $files, Deadline $deadline): array
    {
        $session = new Session($quic);
        $loop = Loop::running();
        $main = Fiber::getCurrent() ?? throw new LogicException('HTTP/3 downloads run only inside Loop::run().');
        $outcomes = [];
        $left = \count($files);

        foreach ($files as [$url, $path, $target]) {
            $loop->spawn(static function () use ($session, $authority, $url, $path, $target, $deadline, $loop, $main, &$outcomes, &$left): void {
                try {
                    $outcomes[$url] = self::fetch($session, [[':method', 'GET'], [':scheme', 'https'], [':authority', $authority], [':path', $path]], $target, $deadline);
                } finally {
                    --$left;
                    $loop->wake($main);
                }
            });
        }

        while ($left > 0) {
            $loop->park();
        }

        return $outcomes;
    }

    /** @param list<array{string, string}> $fields */
    private static function fetch(Session $session, array $fields, string $target, Deadline $deadline): ?string
    {
        try {
            [$status, , $sink] = $session->send($fields, static fn(): ?string => null, false, $deadline, static fn(): BodySink => BodySink::open(new DownloadFile($target), null, null, null));
            $sink->finish()->close();
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }

        return $status === 200 ? null : \sprintf('the server answered with status %d', $status);
    }
}
