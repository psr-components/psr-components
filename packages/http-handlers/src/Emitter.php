<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers;

use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Handlers\Exceptions\HeadersAlreadySent;
use PsrComponents\Http\Handlers\Exceptions\InvalidChunkSize;
use PsrComponents\Http\Handlers\Exceptions\InvalidResponse;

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

        $headers = $response->getHeaders();

        foreach ($headers as $name => $values) {
            foreach ([$name, ...$values] as $text) {
                if (strpbrk((string) $text, "\r\n\0") !== false) {
                    throw new InvalidResponse($response, \sprintf('the %s header holds a line break or NUL byte, which PHP refuses to send', addcslashes((string) $name, "\0..\37\177")));
                }
            }
        }

        $status = $response->getStatusCode();
        $hasBody = $status >= 200 && $status !== 204 && $status !== 304;
        $body = $response->getBody();

        if ($hasBody && !$body->isReadable()) {
            throw new InvalidResponse($response, 'its body is not readable');
        }

        foreach ($headers as $name => $values) {
            $replace = strcasecmp((string) $name, 'Set-Cookie') !== 0;

            foreach ($values as $value) {
                header($name . ': ' . $value, $replace);
                $replace = false;
            }
        }

        $version = $response->getProtocolVersion();
        $reason = $response->getReasonPhrase();
        header(\sprintf('HTTP/%s %d%s', $version === '1.0' ? '1.0' : '1.1', $status, $reason === '' ? '' : ' ' . $reason), true, $status);

        if (!$hasBody) {
            return;
        }

        for ($level = \count($buffers) - 1; $level >= 0; $level--) {
            if ($buffers[$level]['name'] !== 'default output handler' || ($buffers[$level]['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                break;
            }

            ob_end_clean();
        }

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
