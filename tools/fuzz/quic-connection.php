<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\FrameCodec;
use PsrComponents\Http\Client\Internal\Quic\Php\InitialSecrets;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\Tests\Support\Quic\Link;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
/** @var (Closure(int): string)|null $applicationError */
$applicationError ??= null;
/** @var (Closure(string): void)|null $keyLog */
$keyLog ??= null;

$run = static function (string $input, bool $measured) use ($applicationError, $keyLog): void {
    static $initialKeys = InitialSecrets::for(TestServer::CLIENT_DCID)[1];

    $before = memory_get_usage();
    $client = TestServer::core(applicationError: $applicationError, trust: Tls::insecure(), keyLog: $keyLog);
    $server = new TestServer();
    $link = new Link($client, $server);
    $stage = ord($input[0] ?? "\0") % 3;

    if ($stage === 1) {
        $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    } elseif ($stage === 2) {
        $link->run(static fn(): bool => $client->answered(), 1_000 * Link::MS);
    }

    $now = $link->now;
    $initialNumber = 100;
    $failure = $client->failure();
    $own = static function (?Failure $failure): void {
        if ($failure?->getPrevious() instanceof Throwable) {
            throw new LogicException('The connection failed on an error of its own: ' . $failure->getMessage(), 0, $failure->getPrevious());
        }
    };
    $own($failure);
    $offset = 1;
    $length = strlen($input);

    while ($offset < $length) {
        $selector = ord($input[$offset++]) % 5;
        $size = VarInt::read($input, $offset);

        if ($size === null) {
            break;
        }

        $payload = substr($input, $offset, $size);
        $offset += $size;

        try {
            if ($selector < 2) {
                $type = $selector === 0 && $stage === 1 ? PacketType::OneRtt : PacketType::Initial;

                try {
                    $frames = FrameCodec::parse($payload, $type);
                } catch (ProtocolError) {
                    continue;
                }

                $client->receive($type === PacketType::OneRtt
                    ? $server->seal($frames)
                    : Packets::seal($type, TestServer::CLIENT_SCID, TestServer::SCID, '', $initialNumber++, -1, str_pad(implode('', array_map(FrameCodec::encode(...), $frames)), 24, "\0"), $initialKeys), $now);
            } elseif ($selector === 2) {
                $client->receive($payload, $now);
            } elseif ($selector === 3) {
                $now += (strlen($payload) > 1 ? (ord($payload[0]) << 8) | ord($payload[1]) : ord($payload[0] ?? "\0")) * Link::MS;
                $client->expire($now);
            } else {
                $call = ord($payload[0] ?? "\0");
                $id = ord($payload[1] ?? "\0");

                try {
                    match (($call & 0x07) % 6) {
                        0 => $client->openBidirectional(),
                        1 => $client->write($id, substr($payload, 2), ($call & 0x80) !== 0),
                        2 => $client->read($id),
                        3 => $client->reset($id, $call >> 3),
                        4 => $client->stop($id, $call >> 3),
                        5 => $client->openUnidirectional(),
                    };
                } catch (LogicException) {
                }
            }

            for ($sent = 0; $client->transmit($now) !== null; ++$sent) {
                if ($sent === 64) {
                    throw new LogicException('transmit() returned more than 64 datagrams after one operation.');
                }
            }
        } catch (Failure $thrown) {
            if ($thrown !== $client->failure()) {
                throw new LogicException('A call threw a failure that is not the failure of its connection.', 0, $thrown);
            }
        }

        $current = $client->failure();

        if ($failure instanceof Failure && $current !== $failure) {
            throw new LogicException('The failure of a connection changed after it failed.', 0, $current);
        }

        $failure = $current;
        $own($failure);
    }

    if ($measured && memory_get_usage() - $before >= 8 << 20) {
        throw new LogicException(sprintf('One input of %d bytes left %d bytes in use.', $length, memory_get_usage() - $before));
    }
};

$config->setTarget(static function (string $input) use ($run): void {
    static $mutatorWarnings = MutatorWarnings::ignore();
    static $warm = false;

    if (!$warm) {
        $warm = true;

        foreach ((array) glob(__DIR__ . '/corpus/quic-connection/*') as $seed) {
            $run((string) file_get_contents((string) $seed), false);
        }
    }

    $run($input, true);
});
$config->setAllowedExceptions([]);
$config->setMaxLen(8192);
