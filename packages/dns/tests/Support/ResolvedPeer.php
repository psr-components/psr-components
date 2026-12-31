<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

use Closure;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Listener;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Scope;

final class ResolvedPeer
{
    /** @var list<array{method: string, parameters: array<mixed>}> */
    public array $calls = [];

    /** @var list<string> */
    public array $received = [];

    public int $ended = 0;

    /** @param Closure(string, array<mixed>): (array<mixed>|string|Closure(Connection): void|null) $script */
    private function __construct(public readonly string $path, private readonly Closure $script) {}

    /**
     * @template T
     * @param Closure(string, array<mixed>): (array<mixed>|string|Closure(Connection): void|null) $script
     * @param Closure(self): T $body
     * @return T
     */
    public static function serve(Closure $script, Closure $body): mixed
    {
        return Scope::open(static function (Scope $scope) use ($script, $body): mixed {
            $peer = new self(Machine::path('resolved.sock'), $script);
            $listener = Unix::listen($peer->path);
            $scope->spawn(static function () use ($peer, $scope, $listener): void {
                $peer->accept($scope, $listener);
            });

            try {
                return $body($peer);
            } finally {
                $scope->cancel();
                $listener->close();
            }
        }, timeout: 10);
    }

    private function accept(Scope $scope, Listener $listener): void
    {
        while (($connection = $listener->accept()) instanceof Connection) {
            $scope->spawn(function () use ($connection): void {
                $this->converse($connection);
            });
        }
    }

    private function converse(Connection $connection): void
    {
        $buffer = '';

        try {
            while (($end = strpos($buffer, "\0")) === false) {
                $bytes = $connection->read();

                if ($bytes === '') {
                    ++$this->ended;
                }

                if ($bytes === null || $bytes === '') {
                    return;
                }

                $buffer .= $bytes;
            }

            $this->received[] = substr($buffer, 0, $end + 1);

            /** @var array{method: string, parameters: array<mixed>} $request */
            $request = json_decode(substr($buffer, 0, $end), true, 512, JSON_THROW_ON_ERROR);
            $this->calls[] = ['method' => $request['method'], 'parameters' => $request['parameters']];
            $answer = ($this->script)($request['method'], $request['parameters']);

            if ($answer instanceof Closure) {
                $answer($connection);
            } elseif (is_array($answer)) {
                $connection->write(json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\0");
            } elseif (is_string($answer)) {
                $connection->write($answer);
            }

            while (($bytes = $connection->read()) !== null && $bytes !== '') {
            }

            if ($bytes === '') {
                ++$this->ended;
            }
        } catch (ConnectionLost) {
            ++$this->ended;
        } catch (SocketClosed) {
        } finally {
            $connection->close();
        }
    }
}
