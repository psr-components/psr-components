<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use Closure;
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
     * @param Closure(string, ?string): void $settle
     */
    public static function download(QuicConnection $quic, string $authority, array $files, Deadline $deadline, Closure $settle): void
    {
        $session = new Session($quic);
        $loop = Loop::running();
        $main = Fiber::getCurrent() ?? throw new LogicException('HTTP/3 downloads run only inside Loop::run().');
        $left = \count($files);

        foreach ($files as [$url, $path, $target]) {
            $loop->spawn(static function () use ($session, $authority, $url, $path, $target, $deadline, $loop, $main, $settle, &$left): void {
                try {
                    $settle($url, self::fetch($session, [[':method', 'GET'], [':scheme', 'https'], [':authority', $authority], [':path', $path]], $target, $deadline));
                } finally {
                    --$left;
                    $loop->wake($main);
                }
            });
        }

        while ($left > 0) {
            $loop->park();
        }
    }

    /** @param list<array{string, string}> $fields */
    private static function fetch(Session $session, array $fields, string $target, Deadline $deadline): ?string
    {
        $files = new DownloadFile($target);

        try {
            [$status, , $sink] = $session->send($fields, static fn(): ?string => null, false, $deadline, static fn(): BodySink => BodySink::open($files, null, null, null));
            $sink->finish()->close();
        } catch (RuntimeException $error) {
            return $error->getMessage();
        } finally {
            $files->close();
        }

        return $status === 200 ? null : \sprintf('the server answered with status %d', $status);
    }
}
