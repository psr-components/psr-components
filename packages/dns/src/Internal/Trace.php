<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

/** @internal */
final class Trace
{
    public const string SILENT = 'no reply';

    public const string FAILURE = 'server failure';

    public const string REFUSED = 'refused';

    public const string FORMAT = 'format error';

    public const string MALFORMED = 'malformed reply';

    public const string LOST = 'connection lost';

    public const string UNREACHABLE = 'cannot be reached';

    public const string CUT = 'cut off';

    public const string DESCRIPTORS = 'descriptor limit';

    public const string CHAIN = 'alias chain longer than 8';

    public const string LOOP = 'alias loop';

    /** @var list<array{server: string, outcome: string}> */
    private array $tries = [];

    /** @var list<self> */
    private array $linked = [];

    public function add(string $server, string $outcome): void
    {
        $this->tries[] = ['server' => $server, 'outcome' => $outcome];
    }

    public function link(self $other): void
    {
        $this->linked[] = $other;
    }

    /** @return list<array{server: string, outcome: string}> */
    public function tries(): array
    {
        $tries = $this->tries;

        foreach ($this->linked as $other) {
            $tries = [...$tries, ...$other->tries()];
        }

        return $tries;
    }
}
