<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Closure;
use Error;
use Exception;
use Generator;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Internal\Fields\RequestFields;
use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
use PsrComponents\Http\Client\Internal\Http1\Framing;
use PsrComponents\Http\Client\Internal\Http1\FramingKind;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
use PsrComponents\Http\Client\Internal\Http1\ResponseHead;
use PsrComponents\Http\Client\Internal\Http1\ResponseParser;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
use PsrComponents\Http\Client\Internal\Http2\Session;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError as Http3ProtocolError;
use PsrComponents\Http\Client\Internal\Io\Budget;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

/**
 * @internal
 */
final readonly class Exchange
{
    private const int CHUNK = 65_536;

    /**
     * @param list<string> $credentials
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private bool $decompress,
        private ?int $maxBodySize = null,
        private ?int $maxCompressionRatio = null,
        private array $credentials = [],
    ) {}

    public function send(RequestInterface $request, Connection $connection, Deadline $deadline, ?string $target = null, bool &$answered = false): ResponseInterface
    {
        $target ??= RequestWriter::target($request);

        if ($connection->shared()) {
            return $this->stream($request, $target, $connection, $deadline, $answered);
        }

        try {
            return $this->exchange($request, $target, $connection, $deadline);
        } catch (Failure $failure) {
            $connection->reusable = false;

            throw new NetworkError($request, $failure->failure, $connection->wrote, $failure->getMessage());
        } catch (Malformed $malformed) {
            $connection->reusable = false;

            throw self::unreadable($request, $malformed);
        }
    }

    private function stream(RequestInterface $request, string $target, Connection $connection, Deadline $deadline, bool &$answered): ResponseInterface
    {
        $session = $connection->session ??= new Session($connection, new Hpack(credentials: $this->credentials));
        $decompress = $this->decompress && !$request->hasHeader('Range');
        $head = strtoupper($request->getMethod()) === 'HEAD';
        $decode = $decompress && !$request->hasHeader('Accept-Encoding') && !$head;
        $chunks = self::chunks($request, RequestWriter::framing($request));
        $body = static function () use ($chunks): ?string {
            if (!$chunks->valid()) {
                return null;
            }

            $chunk = $chunks->current();
            $chunks->next();

            return $chunk;
        };
        $sinkFor = function (int $status, array $fields) use ($decode, $connection, &$answered): BodySink {
            /** @var list<array{string, string}> $fields */
            $answered = true;
            $codings = [];

            foreach ($fields as [$name, $value]) {
                if ($name === 'content-encoding') {
                    $codings[] = $value;
                }
            }

            $decoder = $decode && $status !== 204 && $status !== 304 ? Decoder::for(implode(',', $codings)) : null;

            return BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder, $decoder instanceof Decoder || $connection->protocol === '3' ? $connection->budget : null);
        };

        try {
            [$status, $fields, $sink] = $session->send(RequestFields::build($request, $decompress, $target), $body, $head, $deadline, $sinkFor);

            return $this->response($request, new ResponseHead($status, '', $connection->protocol, ...self::headers($fields)), $sink->finish(), $sink->decodes());
        } catch (Unprocessed $unprocessed) {
            throw new Retryable(new NetworkError($request, NetworkFailure::Closed, false, $unprocessed->getMessage()), true);
        } catch (Failure $failure) {
            $error = new NetworkError($request, $failure->failure, $failure->sent ?? $connection->wrote, $failure->getMessage());

            throw $failure->stale ? new Retryable($error, false) : $error;
        } catch (Oversized $oversized) {
            throw new RequestError($request, $oversized->getMessage());
        } catch (Malformed|ProtocolError|Http3ProtocolError $error) {
            throw self::unreadable($request, $error);
        }
    }

    private static function unreadable(RequestInterface $request, Malformed|ProtocolError|Http3ProtocolError $error): Error|ResponseError
    {
        $cause = $error->getPrevious();

        return $cause instanceof Error ? $cause : new ResponseError($request, $error->getMessage(), $cause);
    }

    /**
     * @param list<array{string, string}> $fields
     * @return array{array<int|string, list<string>>, array<string, string>}
     */
    private static function headers(array $fields): array
    {
        $headers = [];
        $names = [];

        foreach ($fields as [$name, $value]) {
            $headers[$name][] = $value;
            $names[$name] = $name;
        }

        return [$headers, $names];
    }

    private function exchange(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
    {
        $framing = RequestWriter::framing($request);
        $decompress = $this->decompress && !$request->hasHeader('Range');
        $chunks = self::chunks($request, $framing);
        $chunks->current();
        $connection->write(RequestWriter::head($request, $decompress, $target), $deadline);
        $buffer = '';
        $head = null;

        if ($framing->kind !== FramingKind::None && strcasecmp($request->getHeaderLine('Expect'), '100-continue') === 0) {
            $head = $this->awaitContinue($connection, $buffer, $deadline->earlier(Deadline::in(1)), $deadline);

            if ($head instanceof ResponseHead && $head->status >= 200) {
                $connection->reusable = false;
            } else {
                $head = null;
                $this->writeBody($chunks, $framing, $connection, $deadline);
            }
        } else {
            $this->writeBody($chunks, $framing, $connection, $deadline);
        }

        $head ??= $this->finalHead($request, $connection, $buffer, $deadline);
        $bodyFraming = Framing::forResponse($head, $request->getMethod());
        $decoder = $decompress && !$request->hasHeader('Accept-Encoding') && $bodyFraming->kind !== FramingKind::None
            ? Decoder::for(implode(',', $head->header('Content-Encoding')))
            : null;

        $sink = BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder, $decoder instanceof Decoder ? $connection->budget : null);
        $this->readBody($bodyFraming, $connection, $buffer, $decoder instanceof Decoder ? self::storing($sink, $connection->budget) : $sink->push(...), $deadline);
        $body = $sink->finish();

        $requestCloses = in_array('close', array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', $request->getHeaderLine('Connection'))), true);
        $legacyFraming = $head->version === '1.0' && $head->header('Transfer-Encoding') !== [];

        if (!$head->keepAlive() || $bodyFraming->kind === FramingKind::UntilClose || $requestCloses || $legacyFraming) {
            $connection->reusable = false;
        }

        return $this->response($request, $head, $body, $decoder instanceof Decoder);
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

            if ($head instanceof ResponseHead) {
                return $head;
            }

            $data = $connection->read($deadline);

            if ($data === '') {
                throw new Failure(NetworkFailure::Closed, 'the server closed the connection before sending a complete response');
            }

            $buffer .= $data;
        }
    }

    /** @param Generator<int, string> $chunks */
    private function writeBody(Generator $chunks, Framing $framing, Connection $connection, Deadline $deadline): void
    {
        try {
            if ($chunks->valid()) {
                foreach ($chunks as $bytes) {
                    $connection->write($framing->kind === FramingKind::Chunked ? RequestWriter::chunk($bytes) : $bytes, $deadline);
                }
            }
        } catch (RequestError $error) {
            $connection->close();

            throw $error;
        }

        if ($framing->kind === FramingKind::Chunked) {
            $connection->write(RequestWriter::lastChunk(), $deadline);
        }
    }

    /** @return Generator<int, string> */
    private static function chunks(RequestInterface $request, Framing $framing): Generator
    {
        if ($framing->kind === FramingKind::None) {
            return;
        }

        $body = $request->getBody();
        $position = self::fromBody($request, static fn(): ?int => $body->isSeekable() ? $body->tell() : null);

        if ($position !== null) {
            self::fromBody($request, static fn() => $body->rewind());
        }

        try {
            if ($framing->kind === FramingKind::Chunked) {
                while (($bytes = self::fromBody($request, static fn(): string => $body->read(self::CHUNK))) !== '') {
                    yield $bytes;
                }

                return;
            }

            $remaining = $framing->length;
            $declared = $request->hasHeader('Content-Length');

            do {
                $bytes = $remaining > 0 ? self::fromBody($request, static fn(): string => $body->read(min(self::CHUNK, $remaining))) : '';

                if ($bytes === '' && $remaining > 0) {
                    throw new RequestError($request, $declared
                        ? sprintf('the body ended after %d of its %d declared bytes. Remove Content-Length and the client sets it from the body', $framing->length - $remaining, $framing->length)
                        : sprintf('the body ended after %d of the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length - $remaining, $framing->length));
                }

                $remaining -= strlen($bytes);

                if ($remaining === 0 && self::fromBody($request, static fn(): string => $body->read(1)) !== '') {
                    throw new RequestError($request, $declared
                        ? sprintf('the body is longer than its Content-Length of %d bytes. Remove Content-Length and the client sets it from the body', $framing->length)
                        : sprintf('the body is longer than the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length));
                }

                if ($bytes !== '') {
                    yield $bytes;
                }
            } while ($remaining > 0);
        } finally {
            if ($position !== null) {
                try {
                    $body->seek($position);
                } catch (Throwable) {
                }
            }
        }
    }

    /**
     * @template T
     * @param Closure(): T $call
     * @return T
     */
    private static function fromBody(RequestInterface $request, Closure $call): mixed
    {
        try {
            return $call();
        } catch (Cancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $error) {
            throw new RequestError($request, 'the body could not be read: ' . rtrim($error->getMessage(), '.') . '. Pass a readable stream');
        }
    }

    /** @return Closure(string): void */
    private static function storing(BodySink $sink, Budget $budget): Closure
    {
        return static function (string $bytes) use ($sink, $budget): void {
            foreach (str_split($bytes, Decoder::SLICE) as $slice) {
                $sink->push($slice);
                $budget->pace();
            }
        };
    }

    /** @param Closure(string): void $body */
    private function readBody(Framing $framing, Connection $connection, string &$buffer, Closure $body, Deadline $deadline): void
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
                    $body($take);
                    $remaining -= strlen($take);
                    $buffer = substr($buffer, strlen($take));
                }

                break;

            case FramingKind::Chunked:
                $decoder = new ChunkedDecoder();
                $body($decoder->feed($buffer));

                while (!$decoder->done()) {
                    $data = $connection->read($deadline);

                    if ($data === '') {
                        throw new Failure(NetworkFailure::Closed, 'the server closed the connection before the last chunk');
                    }

                    $body($decoder->feed($data));
                }

                $buffer = $decoder->rest();

                break;

            case FramingKind::UntilClose:
                $body($buffer);
                $buffer = '';

                while (($data = $connection->read($deadline)) !== '') {
                    $body($data);
                }
        }

        if ($buffer !== '') {
            $connection->reusable = false;
        }
    }

    private function response(RequestInterface $request, ResponseHead $head, StreamInterface $body, bool $decoded): ResponseInterface
    {
        try {
            $response = $this->responseFactory->createResponse($head->status, $head->reason)->withProtocolVersion($head->version);

            foreach ($head->headers as $name => $values) {
                foreach ($values as $value) {
                    $response = $response->withAddedHeader((string) $name, $value);
                }
            }

            if ($decoded) {
                $response = $response->withoutHeader('Content-Encoding')->withoutHeader('Transfer-Encoding')->withHeader('Content-Length', (string) $body->getSize());
            }

            return $response->withBody($body);
        } catch (Exception $error) {
            throw new ResponseError($request, $error->getMessage(), $error);
        }
    }
}
