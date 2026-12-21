<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Closure;
use PHPUnit\Framework\AssertionFailedError;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\Role;
use PsrComponents\Http\Client\Internal\Quic\Php\Streams;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use Random\Randomizer;

final class StreamPeers
{
    public static function params(int $data = 1 << 24, int $streamData = 1 << 20, int $streams = 100): TransportParameters
    {
        return new TransportParameters(
            initialMaxData: $data,
            initialMaxStreamDataBidiLocal: $streamData,
            initialMaxStreamDataBidiRemote: $streamData,
            initialMaxStreamDataUni: $streamData,
            initialMaxStreamsBidi: $streams,
            initialMaxStreamsUni: $streams,
        );
    }

    public static function client(TransportParameters $server): Streams
    {
        return new Streams(Role::Client, TransportParameters::client('client01'), $server);
    }

    public static function error(Closure $action): ProtocolError
    {
        try {
            $action();
        } catch (ProtocolError $e) {
            return $e;
        }

        throw new AssertionFailedError('Expected a ProtocolError, but none was thrown.');
    }

    /**
     * @return array{string, int}
     */
    public static function transfer(Streams $sender, int $id, Streams $receiver, string $payload, Randomizer $random, float $loss): array
    {
        $send = $sender->send($id) ?? throw new AssertionFailedError('The sending stream is closed.');
        $receive = $receiver->receive($id) ?? throw new AssertionFailedError('The receiving stream is closed.');
        $written = 0;
        $total = \strlen($payload);
        $finWritten = false;
        $received = '';
        $losses = 0;

        for ($round = 0; $round < 100_000 && (!$receive->finished() || !$send->done()); ++$round) {
            if (!$finWritten) {
                $chunk = substr($payload, $written, 16_384);
                $last = $written + \strlen($chunk) === $total;
                $accepted = $send->write($chunk, $last);
                $written += $accepted;
                $finWritten = $last && $accepted === \strlen($chunk);
            }

            $frames = [];
            while (($frame = $send->next(1_100)) !== null) {
                $frames[] = $frame;
            }

            foreach ($random->shuffleArray($frames) as $frame) {
                $length = \strlen($frame->data);
                if ($random->nextFloat() < $loss) {
                    $send->lost($frame->offset, $length, $frame->fin);
                    ++$losses;

                    continue;
                }
                $receiver->connectionData($receive->data($frame));
                if ($random->nextFloat() < 0.1) {
                    $receiver->connectionData($receive->data($frame));
                }
                if ($random->nextFloat() < $loss / 2) {
                    $send->lost($frame->offset, $length, $frame->fin);
                } else {
                    $send->acked($frame->offset, $length, $frame->fin);
                }
            }

            $received .= $receive->read();

            foreach ($receiver->updates() as $update) {
                if ($update instanceof MaxStreamData) {
                    $sender->send($update->streamId)?->credit($update->maximum);
                } elseif ($update instanceof MaxData) {
                    $sender->maxData($update);
                }
            }
        }

        return [$received, $losses];
    }
}
