<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Amp\Cancellation;
use Amp\Dns\DnsRecord;
use Amp\Dns\DnsResolver;
use Amp\Dns\MissingDnsRecordException;
use Amp\Socket\BindContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\ResourceServerSocket;
use Amp\Socket\Socket;
use Closure;
use Generator;
use InvalidArgumentException;
use Override;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Listener;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Scope;
use React\Async;
use React\Dns\Model\Message;
use React\Dns\Resolver\ResolverInterface;
use React\EventLoop\Loop;
use React\Promise;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use React\Socket\SocketServer;
use RuntimeException;
use Throwable;

use function Amp\async;
use function Amp\Socket\connect;
use function Amp\Socket\listen;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
final class TcpBench
{
    private const int BYTES = 67_108_864;

    private const int CHUNK = 65_536;

    private const int CONNECTIONS = 1_000;

    private const float ATTEMPT_TIMEOUT = 0.25;

    private const string IPV4 = '127.0.0.1';

    private const string IPV6 = '::1';

    private const string SPARE_IPV4 = '127.0.0.2';

    private const string NAME = 'localhost';

    private string $name = '';

    /** @var list<Closure(): void> */
    private array $closers = [];

    private string $address = '';

    private int $port = 0;

    /** @var list<string> */
    private array $psrAddresses = [];

    private Connection $psrClient;

    private Connection $psrServer;

    private Listener $psrListener;

    private Socket $amphpClient;

    private Socket $amphpServer;

    private ResourceServerSocket $amphpListener;

    private DnsSocketConnector $amphpConnector;

    private ConnectionInterface $reactClient;

    private ConnectionInterface $reactServer;

    private SocketServer $reactListener;

    private Connector $reactConnector;

    public int $received = 0;

    public int $counted = 0;

    public int $accepted = 0;

    public int $connected = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield from $this->competitors();
    }

    /** @return Generator<string, array{name: string}> */
    public function competitors(): Generator
    {
        yield 'amphp' => ['name' => 'amphp'];
        yield 'react' => ['name' => 'react'];
    }

    /** @return Generator<string, array{name: string}> */
    public function connectImplementations(): Generator
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            return;
        }

        yield from $this->implementations();
    }

    /** @param array{name: string}|array{} $params */
    public function setUp(array $params): void
    {
        if ($params === []) {
            return;
        }

        $this->name = $params['name'];
    }

    public function openConnection(): void
    {
        match ($this->name) {
            'psr-components' => $this->psrConnection(),
            'amphp' => $this->amphpConnection(),
            'react' => $this->reactConnection(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    public function openListener(): void
    {
        if ($this->name === '') {
            return;
        }

        match ($this->name) {
            'psr-components' => $this->psrListener(),
            'amphp' => $this->amphpListener(),
            'react' => $this->reactListener(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    public function openDeadAndLive(): void
    {
        match ($this->name) {
            'psr-components' => $this->psrAddresses = [self::IPV4, $this->deadAndLive(self::IPV4, self::IPV6, self::SPARE_IPV4)],
            'amphp' => $this->amphpConnector = new DnsSocketConnector(self::amphpResolver($this->deadAndLive(self::IPV4, self::IPV6, self::SPARE_IPV4))),
            'react' => $this->reactConnector = new Connector(['tcp' => ['tcp_nodelay' => true], 'dns' => self::reactResolver($this->deadAndLive(self::IPV6, self::IPV4))]),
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

    #[BeforeMethods('openConnection')]
    #[ParamProviders('implementations')]
    #[Revs(10)]
    #[Iterations(10)]
    public function benchEcho1000(): void
    {
        $this->received = match ($this->name) {
            'psr-components' => Echoes::psrComponents($this->psrClient, $this->psrServer),
            'amphp' => Echoes::amphp($this->amphpClient, $this->amphpServer),
            'react' => Echoes::react($this->reactClient, $this->reactServer),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    #[BeforeMethods('openConnection')]
    #[ParamProviders('implementations')]
    #[Revs(1)]
    #[Iterations(10)]
    public function benchOneWay64M(): void
    {
        $this->counted = match ($this->name) {
            'psr-components' => self::psrOneWay($this->psrClient, $this->psrServer),
            'amphp' => self::amphpOneWay($this->amphpClient, $this->amphpServer),
            'react' => self::reactOneWay($this->reactClient, $this->reactServer),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    #[BeforeMethods('openListener')]
    #[ParamProviders('connectImplementations')]
    #[Revs(1)]
    #[Iterations(10)]
    public function benchConnect1000(): void
    {
        if ($this->name === '') {
            return;
        }

        $this->accepted = match ($this->name) {
            'psr-components' => self::psrConnects($this->psrListener),
            'amphp' => self::amphpConnects($this->amphpListener, $this->address),
            'react' => self::reactConnects($this->reactListener, $this->reactConnector, $this->address),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    #[BeforeMethods('openDeadAndLive')]
    #[ParamProviders('implementations')]
    #[Revs(1)]
    #[Iterations(5)]
    public function benchSecondAddress(): void
    {
        $this->connected = match ($this->name) {
            'psr-components' => self::psrSecondAddress($this->psrAddresses, $this->port),
            'amphp' => self::amphpSecondAddress($this->amphpConnector, $this->address),
            'react' => self::reactSecondAddress($this->reactConnector, $this->address),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private function psrListener(): void
    {
        $this->psrListener = $listener = Tcp::listen(self::IPV4, 0);
        $this->closers[] = $listener->close(...);
    }

    private function psrConnection(): void
    {
        $this->psrListener();
        $this->psrClient = $client = Tcp::connect(self::IPV4, (int) $this->psrListener->port, timeout: 5);
        $this->closers[] = $client->close(...);
        $this->psrServer = $server = $this->psrListener->accept(timeout: 5) ?? throw new RuntimeException('The psr-components listener accepted nothing within 5 seconds.');
        $this->closers[] = $server->close(...);
    }

    private function amphpListener(): void
    {
        $this->amphpListener = $listener = listen('127.0.0.1:0', new BindContext()->withTcpNoDelay());
        $this->closers[] = $listener->close(...);
        $this->address = $listener->getAddress()->toString();
    }

    private function amphpConnection(): void
    {
        $this->amphpListener();
        $this->amphpClient = $client = connect($this->address, new ConnectContext()->withTcpNoDelay());
        $this->closers[] = $client->close(...);
        $this->amphpServer = $server = $this->amphpListener->accept() ?? throw new RuntimeException('The AMPHP listener closed before it accepted.');
        $this->closers[] = $server->close(...);
    }

    private function reactListener(): void
    {
        $this->reactListener = $listener = new SocketServer('127.0.0.1:0', ['tcp' => ['tcp_nodelay' => true]]);
        $this->closers[] = $listener->close(...);
        $this->reactConnector = new Connector(['tcp' => ['tcp_nodelay' => true], 'dns' => false]);
        $this->address = $listener->getAddress() ?? throw new RuntimeException('The ReactPHP listener has no address.');
    }

    private function reactConnection(): void
    {
        $this->reactListener();
        /** @var Deferred<ConnectionInterface> $accepted */
        $accepted = new Deferred();
        $this->reactListener->on('connection', static function (ConnectionInterface $connection) use ($accepted): void {
            $accepted->resolve($connection);
        });
        $this->reactListener->on('error', static function (Throwable $error) use ($accepted): void {
            $accepted->reject($error);
        });
        $this->reactClient = $client = Async\await($this->reactConnector->connect($this->address));
        $this->closers[] = $client->close(...);
        $this->reactServer = $server = Async\await($accepted->promise());
        $this->closers[] = $server->close(...);
    }

    private function deadAndLive(string $dead, string ...$lives): string
    {
        for ($attempt = 0; $attempt < 16; ++$attempt) {
            $listener = self::listen($dead, 0, 1);
            $name = stream_socket_get_name($listener, false);

            if ($name === false || preg_match('/:(\d+)$/', $name, $match) !== 1) {
                throw new RuntimeException("The listener on {$dead} has no port.");
            }

            $port = (int) $match[1];

            foreach ($lives as $live) {
                $accepting = @stream_socket_server('tcp://' . self::host($live) . ":{$port}");

                if ($accepting !== false) {
                    $this->closers[] = static function () use ($listener, $accepting): void {
                        fclose($accepting);
                        fclose($listener);
                    };
                    $this->port = $port;
                    $this->address = 'tcp://' . self::NAME . ":{$port}";
                    $this->fill($dead, $port);

                    return $live;
                }
            }

            fclose($listener);
        }

        throw new RuntimeException(\sprintf('Cannot listen on %s at the port of a listener on %s in 16 tries, so %s has no live address after the dead one.', implode(' or ', $lives), $dead, $this->name));
    }

    private function fill(string $dead, int $port): void
    {
        $address = self::host($dead) . ":{$port}";
        $queued = [];

        for ($attempt = 0; $attempt < 64; ++$attempt) {
            $probe = stream_socket_client("tcp://{$address}", $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);

            if ($probe === false) {
                throw new RuntimeException("Cannot connect to {$address}: {$message}");
            }

            $read = $except = null;
            $write = [$probe];

            if (stream_select($read, $write, $except, 0, 100_000) !== 1 || stream_socket_get_name($probe, true) === false) {
                fclose($probe);

                return;
            }

            $this->closers[] = static function () use ($probe): void {
                fclose($probe);
            };

            if ($queued !== []) {
                $read = $queued;
                $write = $except = null;

                if (stream_select($read, $write, $except, 0) > 0) {
                    return;
                }
            }

            $queued[] = $probe;
        }

        throw new RuntimeException("{$address} took 64 connections without its queue filling.");
    }

    /** @return resource */
    private static function listen(string $host, int $port, int $backlog): mixed
    {
        $listener = @stream_socket_server('tcp://' . self::host($host) . ":{$port}", $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => $backlog]]));

        return $listener === false ? throw new RuntimeException("Cannot listen on {$host}: {$message}") : $listener;
    }

    private static function host(string $address): string
    {
        return str_contains($address, ':') ? "[{$address}]" : $address;
    }

    private static function psrOneWay(Connection $client, Connection $server): int
    {
        return Scope::open(static function (Scope $scope) use ($client, $server): int {
            $reader = $scope->spawn(static function () use ($server): int {
                $counted = 0;

                while ($counted < self::BYTES) {
                    $chunk = (string) $server->read();

                    if ($chunk === '') {
                        throw new RuntimeException('The client closed the connection.');
                    }

                    $counted += \strlen($chunk);
                }

                return $counted;
            });
            $chunk = str_repeat('x', self::CHUNK);

            for ($i = 0; $i < self::BYTES / self::CHUNK; ++$i) {
                $client->write($chunk);
            }

            return $reader->await();
        });
    }

    private static function amphpOneWay(Socket $client, Socket $server): int
    {
        $counted = 0;
        $reader = async(static function () use ($server, &$counted): void {
            while ($counted < self::BYTES) {
                $counted += \strlen($server->read() ?? throw new RuntimeException('The client closed the connection.'));
            }
        });
        $chunk = str_repeat('x', self::CHUNK);

        for ($i = 0; $i < self::BYTES / self::CHUNK; ++$i) {
            $client->write($chunk);
        }

        $reader->await();

        return $counted;
    }

    private static function reactOneWay(ConnectionInterface $client, ConnectionInterface $server): int
    {
        $chunk = str_repeat('x', self::CHUNK);
        $written = 0;
        $counted = 0;
        $count = static function (string $data) use (&$counted): void {
            $counted += \strlen($data);

            if ($counted >= self::BYTES) {
                Loop::stop();
            }
        };
        $write = static function () use ($client, $chunk, &$written): void {
            while ($written < self::BYTES / self::CHUNK) {
                ++$written;

                if (!$client->write($chunk)) {
                    return;
                }
            }
        };
        $server->on('data', $count);
        $client->on('drain', $write);
        $write();
        Loop::run();
        $server->removeListener('data', $count);
        $client->removeListener('drain', $write);

        return $counted;
    }

    private static function psrConnects(Listener $listener): int
    {
        return Scope::open(static function () use ($listener): int {
            $port = (int) $listener->port;
            $accepted = 0;

            while ($accepted < self::CONNECTIONS) {
                $client = Tcp::connect(self::IPV4, $port);
                $server = $listener->accept() ?? throw new RuntimeException('The psr-components listener stopped accepting.');
                $client->close();
                $server->close();
                ++$accepted;
            }

            return $accepted;
        });
    }

    private static function amphpConnects(ResourceServerSocket $listener, string $address): int
    {
        $context = new ConnectContext()->withTcpNoDelay();
        $accepted = 0;

        while ($accepted < self::CONNECTIONS) {
            $client = connect($address, $context);
            $server = $listener->accept() ?? throw new RuntimeException('The AMPHP listener closed before it accepted.');
            $client->close();
            $server->close();
            ++$accepted;
        }

        return $accepted;
    }

    private static function reactConnects(SocketServer $listener, Connector $connector, string $address): int
    {
        $accepted = 0;
        $ends = [];
        $failure = null;
        $fail = static function (Throwable $error) use (&$failure): void {
            $failure = $error;
            Loop::stop();
        };
        $arrive = static function (ConnectionInterface $end) use ($connector, $address, $fail, &$arrive, &$ends, &$accepted): void {
            $ends[] = $end;

            if (\count($ends) < 2) {
                return;
            }

            foreach ($ends as $open) {
                $open->close();
            }

            $ends = [];

            if (++$accepted < self::CONNECTIONS) {
                $connector->connect($address)->then($arrive, $fail);
            } else {
                Loop::stop();
            }
        };
        $listener->on('connection', $arrive);
        $listener->on('error', $fail);
        $connector->connect($address)->then($arrive, $fail);

        if ($failure === null) {
            Loop::run();
        }

        $listener->removeListener('connection', $arrive);
        $listener->removeListener('error', $fail);

        if ($failure !== null) {
            throw $failure;
        }

        return $accepted;
    }

    /** @param list<string> $addresses */
    private static function psrSecondAddress(array $addresses, int $port): int
    {
        Tcp::connect($addresses, $port, timeout: 5)->close();

        return 1;
    }

    private static function amphpSecondAddress(DnsSocketConnector $connector, string $address): int
    {
        $connector->connect($address, new ConnectContext()->withTcpNoDelay()->withConnectTimeout(self::ATTEMPT_TIMEOUT))->close();

        return 1;
    }

    private static function reactSecondAddress(Connector $connector, string $address): int
    {
        Async\await($connector->connect($address))->close();

        return 1;
    }

    private static function amphpResolver(string $live): DnsResolver
    {
        $records = [new DnsRecord(self::IPV4, DnsRecord::A), new DnsRecord($live, str_contains($live, ':') ? DnsRecord::AAAA : DnsRecord::A)];

        return new class ($records) implements DnsResolver {
            /** @param non-empty-list<DnsRecord> $records */
            public function __construct(private readonly array $records) {}

            #[Override]
            public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array
            {
                return $typeRestriction === null ? $this->records : $this->query($name, $typeRestriction, $cancellation);
            }

            #[Override]
            public function query(string $name, int $type, ?Cancellation $cancellation = null): array
            {
                $records = array_values(array_filter($this->records, static fn(DnsRecord $record): bool => $record->getType() === $type));

                return $records !== [] ? $records : throw new MissingDnsRecordException("{$name} has no record of type {$type}.");
            }
        };
    }

    private static function reactResolver(string $live): ResolverInterface
    {
        $answers = [Message::TYPE_A => [$live], Message::TYPE_AAAA => [self::IPV6]];

        return new class ($answers) implements ResolverInterface {
            /** @param array<int, list<string>> $answers */
            public function __construct(private readonly array $answers) {}

            /**
             * @param string $domain
             * @return PromiseInterface<string>
             */
            #[Override]
            public function resolve($domain): PromiseInterface
            {
                return Promise\resolve($this->answers[Message::TYPE_A][0] ?? throw new RuntimeException("{$domain} has no IPv4 address."));
            }

            /**
             * @param string $domain
             * @return PromiseInterface<list<string>>
             */
            #[Override]
            public function resolveAll($domain, mixed $type): PromiseInterface
            {
                return Promise\resolve(\is_int($type) ? $this->answers[$type] ?? [] : []);
            }
        };
    }
}
