<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers;

use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Handlers\Exceptions\HeadersAlreadySent;
use PsrComponents\Http\Handlers\Exceptions\InvalidChunkSize;

final readonly class Emitter
{
    public function __construct(private int $chunkSize = 8192)
    {
        if ($chunkSize < 1) {
            throw new InvalidChunkSize($chunkSize);
        }
    }

    public function emit(ResponseInterface $response): void
    {
        if (headers_sent($file, $line)) {
            throw new HeadersAlreadySent($file, $line, \sprintf('output started at %s:%d, so headers were already sent', addcslashes($file, "\0..\37\177"), $line));
        }

        /** @var list<array{name: string, flags: int, buffer_used: int}> $buffers */
        $buffers = ob_get_status(true);

        foreach ($buffers as $buffer) {
            if ($buffer['buffer_used'] > 0) {
                throw new HeadersAlreadySent(null, null, \sprintf('an output buffer holds %d bytes, which PHP would send before the response', $buffer['buffer_used']));
            }
        }

        foreach ($response->getHeaders() as $name => $values) {
            $replace = strcasecmp((string) $name, 'Set-Cookie') !== 0;

            foreach ($values as $value) {
                header($name . ': ' . $value, $replace);
                $replace = false;
            }
        }

        $status = $response->getStatusCode();
        $reason = $response->getReasonPhrase();
        header(\sprintf('HTTP/%s %d%s', $response->getProtocolVersion(), $status, $reason === '' ? '' : ' ' . $reason), true, $status);

        if ($status < 200 || $status === 204 || $status === 304) {
            return;
        }

        for ($level = \count($buffers) - 1; $level >= 0; $level--) {
            if ($buffers[$level]['name'] !== 'default output handler' || ($buffers[$level]['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                break;
            }

            ob_end_clean();
        }

        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        while (!$body->eof()) {
            $chunk = $body->read($this->chunkSize);

            if ($chunk !== '') {
                echo $chunk;
                flush();

                continue;
            }

            if ($body->getMetadata('timed_out') === true) {
                break;
            }

            usleep(1000);
        }
    }
}
