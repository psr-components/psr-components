<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Override;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Ready;
use PsrComponents\Http\Client\Internal\Quic\Failures;

/**
 * @internal
 */
final readonly class UdpDatagrams implements Datagrams
{
    private const int MAX_DATAGRAM = 65_527;

    private function __construct(private Udp $udp, private string $address, private int $port) {}

    public static function open(string $address, int $port): self
    {
        $undialable = Failures::undialable($address, $port);

        if ($undialable instanceof Failure) {
            throw $undialable;
        }

        try {
            return new self(Udp::connect($address, $port), $address, $port);
        } catch (ConnectFailed|InvalidOption $failed) {
            $answers = $failed instanceof ConnectFailed ? array_values($failed->answers) : [];

            throw Failures::dial(str_contains($address, ':') ? '[' . $address . ']' : $address, $port, \count($answers) === 1 ? $answers[0] : $failed->getMessage());
        }
    }

    #[Override]
    public function send(string $datagram): void
    {
        try {
            $this->udp->send($datagram, timeout: 0);
        } catch (PeerUnreachable $unreachable) {
            if (str_contains($unreachable->reason, 'refused')) {
                throw Failures::refused($this->port, $this->address);
            }
        } catch (InvalidOption) {
        } catch (SocketClosed) {
            throw Failures::socketClosed();
        }
    }

    #[Override]
    public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
    {
        try {
            return $this->udp->receive(self::MAX_DATAGRAM, min(max($seconds, 0.0), Ready::LONGEST), $kick);
        } catch (PeerUnreachable) {
            throw Failures::refused($this->port, $this->address);
        } catch (DescriptorLimit) {
            throw Failures::descriptorLimit();
        } catch (SocketClosed) {
            throw Failures::socketClosed();
        }
    }

    #[Override]
    public function close(): void
    {
        $this->udp->close();
    }
}
