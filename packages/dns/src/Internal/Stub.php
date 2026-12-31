<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Override;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Ptr;
use PsrComponents\Dns\Source;
use Throwable;

/** @internal */
final readonly class Stub implements Backend
{
    /**
     * @param Closure(): Config $config
     * @param (Closure(): Hosts)|null $hosts
     */
    public function __construct(private Closure $config, private ?Closure $hosts, private Questions $questions, private Reports $reports) {}

    #[Override]
    public function addresses(string $name, Trace $trace): array
    {
        $absolute = $name !== '.' && str_ends_with($name, '.');
        $bare = $absolute ? substr($name, 0, -1) : $name;

        if (self::under($bare, 'localhost')) {
            return [new Outcome($bare, 1, null, records: [A::of($bare, '127.0.0.1', 0)], exists: true), new Outcome($bare, 28, null, records: [Aaaa::of($bare, '::1', 0)], exists: true)];
        }

        if (self::under($bare, 'invalid')) {
            return [new Outcome($bare, 1, null, exists: false), new Outcome($bare, 28, null, exists: false)];
        }

        $listed = $this->listed($bare);

        if ($listed !== null) {
            return $listed;
        }

        $candidates = $absolute || $name === '.' ? [$bare] : self::candidates($bare, ($this->config)());
        $last = array_pop($candidates);

        foreach ($candidates as $candidate) {
            $outcomes = $this->both($candidate, $trace);

            if (self::decided($outcomes[0]) || self::decided($outcomes[1])) {
                return $outcomes;
            }
        }

        return $this->both($last, $trace);
    }

    #[Override]
    public function records(string $name, int $type, Trace $trace): Outcome
    {
        if (self::under($name, 'localhost')) {
            return new Outcome($name, $type, null, records: match ($type) {
                1 => [A::of($name, '127.0.0.1', 0)],
                28 => [Aaaa::of($name, '::1', 0)],
                default => [],
            }, exists: true);
        }

        if (self::under($name, 'invalid')) {
            return new Outcome($name, $type, null, exists: false);
        }

        return $this->questions->ask($name, $type, $trace);
    }

    #[Override]
    public function names(string $address, Trace $trace): Outcome
    {
        $arpa = Arpa::name($address);
        $records = [];

        foreach ($this->hosts instanceof Closure ? ($this->hosts)()->names($address) : [] as $host) {
            try {
                $records[] = Ptr::of($arpa, $host, 0);
            } catch (InvalidOption) {
            }
        }

        if ($records === []) {
            return $this->questions->ask($arpa, 12, $trace);
        }

        $outcome = new Outcome($arpa, 12, Source::Hosts, records: $records, exists: true);
        $this->reports->question($outcome);

        return $outcome;
    }

    #[Override]
    public function close(): void
    {
        $this->questions->close();
    }

    /** @return array{Outcome, Outcome}|null */
    private function listed(string $name): ?array
    {
        $addresses = $this->hosts instanceof Closure ? ($this->hosts)()->addresses($name) : [];

        if ($addresses === []) {
            return null;
        }

        $four = [];
        $six = [];

        foreach ($addresses as $address) {
            $packed = (string) Config::packed($address);
            $text = (string) Config::canonical($address);

            if (\strlen($packed) === 4) {
                $four[] = new A($name, 1, 0, $packed, $text);
            } else {
                $six[] = new Aaaa($name, 28, 0, substr($packed, 0, 16), $text);
            }
        }

        $outcomes = [new Outcome($name, 1, Source::Hosts, records: $four, exists: true), new Outcome($name, 28, Source::Hosts, records: $six, exists: true)];
        $this->reports->question($outcomes[0]);
        $this->reports->question($outcomes[1]);

        return $outcomes;
    }

    /** @return array{Outcome, Outcome} */
    private function both(string $name, Trace $trace): array
    {
        return Families::ask(
            fn(): Outcome|Throwable => $this->family($name, 1, $trace),
            fn(): Outcome|Throwable => $this->family($name, 28, $trace),
        );
    }

    private function family(string $name, int $type, Trace $trace): Outcome|Throwable
    {
        try {
            return $this->questions->ask($name, $type, $trace);
        } catch (Throwable $thrown) {
            return $thrown;
        }
    }

    /** @return non-empty-list<string> */
    private static function candidates(string $name, Config $config): array
    {
        $suffixed = [];

        foreach ($config->search as $suffix) {
            $candidate = $name . '.' . $suffix;

            if (\strlen($candidate) <= 253) {
                $suffixed[] = $candidate;
            }
        }

        return substr_count($name, '.') >= $config->ndots ? [$name, ...$suffixed] : [...$suffixed, $name];
    }

    private static function decided(Outcome $outcome): bool
    {
        return $outcome->records !== [] || $outcome->failure instanceof Throwable;
    }

    private static function under(string $name, string $zone): bool
    {
        $lower = strtolower($name);

        return $lower === $zone || str_ends_with($lower, '.' . $zone);
    }
}
