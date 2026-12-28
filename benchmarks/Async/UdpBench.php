<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Amp\Socket\ResourceUdpSocket;
use Closure;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Scope;
use React\Async;
use React\Datagram\Factory;
use React\Datagram\Socket;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use RuntimeException;

use function Amp\async;
use function Amp\Socket\bindUdpSocket;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
#[ParamProviders('implementations')]
final class UdpBench
{
    private const int ROUND_TRIPS = 1_000;

    private const int DATAGRAM = 1_200;

    private string $name = '';

    /** @var list<Closure(): void> */
    private array $closers = [];

    private Udp $psrLeft;

    private Udp $psrRight;

    private ResourceUdpSocket $amphpLeft;

    private ResourceUdpSocket $amphpRight;

    private Socket $reactLeft;

    private Socket $reactRight;

    public int $received = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'amphp' => ['name' => 'amphp'];
        yield 'react' => ['name' => 'react'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];

        match ($this->name) {
            'psr-components' => $this->psrSockets(),
            'amphp' => $this->amphpSockets(),
            'react' => $this->reactSockets(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    public function tearDown(): void
    {
        foreach (array_reverse($this->closers) as $close) {
            $close();
        }

        $this->closers = [];
    }

    #[Revs(10)]
    #[Iterations(10)]
    public function benchEcho1000(): void
    {
        $this->received = match ($this->name) {
            'psr-components' => self::psrEcho($this->psrLeft, $this->psrRight),
            'amphp' => self::amphpEcho($this->amphpLeft, $this->amphpRight),
            'react' => self::reactEcho($this->reactLeft, $this->reactRight),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private function psrSockets(): void
    {
        $this->psrLeft = $left = Udp::bind('127.0.0.1', 0);
        $this->closers[] = $left->close(...);
        $this->psrRight = $right = Udp::bind('127.0.0.1', 0);
        $this->closers[] = $right->close(...);
    }

    private function amphpSockets(): void
    {
        $this->amphpLeft = $left = bindUdpSocket('127.0.0.1:0');
        $this->closers[] = $left->close(...);
        $this->amphpRight = $right = bindUdpSocket('127.0.0.1:0');
        $this->closers[] = $right->close(...);
    }

    private function reactSockets(): void
    {
        $factory = new Factory();
        $this->reactRight = $right = $this->reactSocket($factory->createServer('127.0.0.1:0'));
        $address = $right->getLocalAddress();

        if (!\is_string($address)) {
            throw new RuntimeException('The ReactPHP datagram socket has no address.');
        }

        $this->reactLeft = $this->reactSocket($factory->createClient($address));
    }

    private function reactSocket(mixed $promise): Socket
    {
        $socket = $promise instanceof PromiseInterface ? Async\await($promise) : null;

        if (!$socket instanceof Socket) {
            throw new RuntimeException('ReactPHP made something other than a datagram socket.');
        }

        $this->closers[] = static function () use ($socket): void {
            $socket->close();
        };

        return $socket;
    }

    private static function psrEcho(Udp $left, Udp $right): int
    {
        return Scope::open(static function (Scope $scope) use ($left, $right): int {
            $scope->spawn(static function () use ($right): void {
                for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                    [$data, $from] = $right->receiveFrom() ?? throw new RuntimeException('The psr-components datagram socket stopped receiving.');
                    $right->send($data, $from);
                }
            });
            $datagram = str_repeat('x', self::DATAGRAM);
            $address = $right->local;
            $received = 0;

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                $left->send($datagram, $address);
                $received += \strlen($left->receive() ?? throw new RuntimeException('The psr-components datagram socket stopped receiving.'));
            }

            return $received;
        });
    }

    private static function amphpEcho(ResourceUdpSocket $left, ResourceUdpSocket $right): int
    {
        $echo = async(static function () use ($right): void {
            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                [$address, $data] = $right->receive() ?? throw new RuntimeException('The AMPHP datagram socket closed.');
                $right->send($address, $data);
            }
        });
        $datagram = str_repeat('x', self::DATAGRAM);
        $address = $right->getAddress();
        $received = 0;

        for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
            $left->send($address, $datagram);
            [, $data] = $left->receive() ?? throw new RuntimeException('The AMPHP datagram socket closed.');
            $received += \strlen($data);
        }

        $echo->await();

        return $received;
    }

    private static function reactEcho(Socket $left, Socket $right): int
    {
        $datagram = str_repeat('x', self::DATAGRAM);
        $received = 0;
        $trips = 0;
        $echo = static function (string $data, string $peer, Socket $socket): void {
            $socket->send($data, $peer);
        };
        $count = static function (string $data) use ($left, $datagram, &$received, &$trips): void {
            $received += \strlen($data);

            if (++$trips < self::ROUND_TRIPS) {
                $left->send($datagram);
            } else {
                Loop::stop();
            }
        };
        $right->on('message', $echo);
        $left->on('message', $count);
        $left->send($datagram);
        Loop::run();
        $right->removeListener('message', $echo);
        $left->removeListener('message', $count);

        return $received;
    }
}
