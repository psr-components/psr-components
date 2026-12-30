<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use LogicException;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Scope;
use Throwable;

/** @internal */
final class Attempts
{
    public const int STAGGER = 250_000_000;

    private ?Socket $winner = null;

    private int $started = 0;

    /** @var array<int, array<string, string>> */
    private array $answers = [];

    private readonly Condition $settled;

    /** @param non-empty-list<Endpoint> $to */
    private function __construct(private readonly Operations $via, private readonly array $to)
    {
        $this->settled = new Condition();
    }

    /**
     * @param non-empty-list<Endpoint> $to
     * @return Socket|array<string, ?string>
     */
    public static function race(Operations $via, array $to, ?int $until, int $stagger = self::STAGGER): Socket|array
    {
        if (count($to) === 1) {
            return $via->connect(self::strand(), $to[0], $until) ?? [$to[0]->address => null];
        }

        $attempts = new self($via, $to);

        if ($until === 0) {
            foreach (array_keys($to) as $index) {
                if ($attempts->attempt($index, 0)) {
                    break;
                }
            }
        } else {
            try {
                Scope::open(static function (Scope $scope) use ($attempts, $until, $stagger): void {
                    $attempts->stagger($scope, $until, $stagger);
                });
            } catch (Throwable $thrown) {
                $attempts->winner?->close();

                throw $thrown;
            }
        }

        return $attempts->outcome();
    }

    private static function strand(): Strand
    {
        return Loop::strand() ?? throw new LogicException('Only a running task can connect; call Tcp::connect() from inside Runtime::run().');
    }

    private function stagger(Scope $scope, ?int $until, int $stagger): void
    {
        $count = count($this->to);
        $next = 0;

        while (!$this->winner instanceof Socket && count($this->answers) < $count) {
            $left = $until === null ? null : $until - hrtime(true);

            if ($left !== null && $left <= 0) {
                break;
            }

            if ($next < $count) {
                $index = $next++;
                $scope->spawn(fn(): bool => $this->attempt($index, null));
            }

            $wait = $next < $count ? min($stagger, $left ?? $stagger) : $left;
            $this->settled->wait($wait === null ? null : $wait / 1_000_000_000);
        }

        $scope->cancel();
    }

    private function attempt(int $index, ?int $until): bool
    {
        ++$this->started;

        try {
            $socket = $this->via->connect(self::strand(), $this->to[$index], $until);
        } catch (ConnectFailed $failed) {
            $this->answers[$index] = $failed->answers;
            $this->settled->wake();

            return false;
        }

        if (!$socket instanceof Socket) {
            return false;
        }

        if ($this->winner instanceof Socket) {
            $socket->close();

            return false;
        }

        $this->winner = $socket;
        $this->settled->wake();

        return true;
    }

    /** @return Socket|array<string, ?string> */
    private function outcome(): Socket|array
    {
        if ($this->winner instanceof Socket) {
            return $this->winner;
        }

        if (count($this->answers) < count($this->to)) {
            $tried = [];

            for ($index = 0; $index < $this->started; ++$index) {
                $tried[] = $this->answers[$index] ?? [$this->to[$index]->address => null];
            }

            return array_replace([], ...$tried);
        }

        ksort($this->answers);

        throw new ConnectFailed($this->to[0]->port, array_replace(...$this->answers));
    }
}
