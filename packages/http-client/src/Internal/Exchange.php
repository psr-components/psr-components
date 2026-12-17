<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
use PsrComponents\Http\Client\Internal\Http1\Framing;
use PsrComponents\Http\Client\Internal\Http1\FramingKind;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
use PsrComponents\Http\Client\Internal\Http1\ResponseHead;
use PsrComponents\Http\Client\Internal\Http1\ResponseParser;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

final readonly class Exchange
{
    private const int CHUNK = 65_536;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
    ) {}

    public function send(RequestInterface $request, Connection $connection, Deadline $deadline): ResponseInterface
    {
        try {
            return $this->exchange($request, $connection, $deadline);
        } catch (Failure $failure) {
            $connection->reusable = false;

            throw new NetworkError($request, $failure->failure, $connection->wrote, $failure->getMessage());
        } catch (Malformed $malformed) {
            $connection->reusable = false;

            throw new ResponseError($request, $malformed->getMessage());
        }
    }

    private function exchange(RequestInterface $request, Connection $connection, Deadline $deadline): ResponseInterface
    {
        $framing = RequestWriter::framing($request);
        $connection->write(RequestWriter::head($request, false), $deadline);
        $buffer = '';
        $head = null;

        if ($framing->kind !== FramingKind::None && strcasecmp($request->getHeaderLine('Expect'), '100-continue') === 0) {
            $head = $this->awaitContinue($connection, $buffer, $deadline->earlier(Deadline::in(1)), $deadline);

            if ($head instanceof \PsrComponents\Http\Client\Internal\Http1\ResponseHead && $head->status >= 200) {
                $connection->reusable = false;
            } else {
                $head = null;
                $this->writeBody($request, $framing, $connection, $deadline);
            }
        } else {
            $this->writeBody($request, $framing, $connection, $deadline);
        }

        $head ??= $this->finalHead($request, $connection, $buffer, $deadline);
        $bodyFraming = Framing::forResponse($head, $request->getMethod());
        $body = $this->streamFactory->createStreamFromFile('php://temp/maxmemory:2097152', 'w+b');
        $this->readBody($bodyFraming, $connection, $buffer, $body, $deadline);
        $body->rewind();

        if (!$head->keepAlive() || $bodyFraming->kind === FramingKind::UntilClose) {
            $connection->reusable = false;
        }

        return $this->response($request, $head, $body);
    }

    private function awaitContinue(Connection $connection, string &$buffer, Deadline $wait, Deadline $deadline): ?ResponseHead
    {
        try {
            $head = $this->nextHead($connection, $buffer, $wait);
        } catch (Failure $failure) {
            if ($failure->failure === NetworkFailure::Timeout && !$deadline->passed()) {
                return null;
            }

            throw $failure;
        }

        return $head->status === 100 ? null : $head;
    }

    private function finalHead(RequestInterface $request, Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    {
        while (true) {
            $head = $this->nextHead($connection, $buffer, $deadline);

            if ($head->status === 101) {
                throw new ResponseError($request, 'the server switched protocols (101), which this client does not support');
            }

            if ($head->status >= 200) {
                return $head;
            }
        }
    }

    private function nextHead(Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    {
        while (true) {
            $head = ResponseParser::head($buffer);

            if ($head instanceof \PsrComponents\Http\Client\Internal\Http1\ResponseHead) {
                return $head;
            }

            $data = $connection->read($deadline);

            if ($data === '') {
                throw new Failure(NetworkFailure::Closed, 'the server closed the connection before sending a complete response');
            }

            $buffer .= $data;
        }
    }

    private function writeBody(RequestInterface $request, Framing $framing, Connection $connection, Deadline $deadline): void
    {
        if ($framing->kind === FramingKind::None) {
            return;
        }

        $body = $request->getBody();
        $position = $body->isSeekable() ? $body->tell() : null;

        if ($position !== null) {
            $body->rewind();
        }

        try {
            if ($framing->kind === FramingKind::Chunked) {
                while (($bytes = $body->read(self::CHUNK)) !== '') {
                    $connection->write(RequestWriter::chunk($bytes), $deadline);
                }

                $connection->write(RequestWriter::lastChunk(), $deadline);

                return;
            }

            $remaining = $framing->length;

            while ($remaining > 0) {
                $bytes = $body->read(min(self::CHUNK, $remaining));

                if ($bytes === '') {
                    $connection->reusable = false;

                    throw new RequestError($request, sprintf('the body ended after %d of its %d declared bytes. Remove Content-Length and the client sets it from the body', $framing->length - $remaining, $framing->length));
                }

                $connection->write($bytes, $deadline);
                $remaining -= strlen($bytes);
            }

            if ($body->read(1) !== '') {
                $connection->reusable = false;

                throw new RequestError($request, sprintf('the body is longer than its Content-Length of %d bytes. Remove Content-Length and the client sets it from the body', $framing->length));
            }
        } finally {
            if ($position !== null) {
                $body->seek($position);
            }
        }
    }

    private function readBody(Framing $framing, Connection $connection, string &$buffer, StreamInterface $body, Deadline $deadline): void
    {
        switch ($framing->kind) {
            case FramingKind::None:
                break;

            case FramingKind::Length:
                $remaining = $framing->length;

                while ($remaining > 0) {
                    if ($buffer === '') {
                        $buffer = $connection->read($deadline);

                        if ($buffer === '') {
                            throw new Failure(NetworkFailure::Closed, sprintf('the server closed the connection after %d of %d body bytes', $framing->length - $remaining, $framing->length));
                        }
                    }

                    $take = substr($buffer, 0, $remaining);
                    $body->write($take);
                    $remaining -= strlen($take);
                    $buffer = substr($buffer, strlen($take));
                }

                break;

            case FramingKind::Chunked:
                $decoder = new ChunkedDecoder();
                $body->write($decoder->feed($buffer));

                while (!$decoder->done()) {
                    $data = $connection->read($deadline);

                    if ($data === '') {
                        throw new Failure(NetworkFailure::Closed, 'the server closed the connection before the last chunk');
                    }

                    $body->write($decoder->feed($data));
                }

                $buffer = $decoder->rest();

                break;

            case FramingKind::UntilClose:
                $body->write($buffer);
                $buffer = '';

                while (($data = $connection->read($deadline)) !== '') {
                    $body->write($data);
                }
        }

        if ($buffer !== '') {
            $connection->reusable = false;
        }
    }

    private function response(RequestInterface $request, ResponseHead $head, StreamInterface $body): ResponseInterface
    {
        try {
            $response = $this->responseFactory->createResponse($head->status, $head->reason)->withProtocolVersion($head->version);

            foreach ($head->headers as $name => $values) {
                foreach ($values as $value) {
                    $response = $response->withAddedHeader($name, $value);
                }
            }

            return $response->withBody($body);
        } catch (Throwable $error) {
            throw new ResponseError($request, $error->getMessage());
        }
    }
}
