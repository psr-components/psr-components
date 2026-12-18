<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

use Closure;
use PsrComponents\Http\Client\Internal\BodySink;
use Throwable;

final class Stream
{
    public int $id = 0;

    public int $sendWindow = 0;

    public bool $sent = false;

    public bool $answered = false;

    public ?int $status = null;

    /** @var list<array{string, string}> */
    public array $fields = [];

    public ?BodySink $sink = null;

    public bool $ended = false;

    public ?Throwable $error = null;

    public ?int $expected = null;

    public int $received = 0;

    public int $unacked = 0;

    /** @param Closure(int, list<array{string, string}>): BodySink $sinkFor */
    public function __construct(public readonly bool $head, public readonly Closure $sinkFor) {}
}
