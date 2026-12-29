<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Dns;

use Generator;
use InvalidArgumentException;
use LibDNS\Decoder\Decoder;
use LibDNS\Decoder\DecoderFactory;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use PsrComponents\Dns\Internal\Decoder as PsrDecoder;
use React\Dns\Protocol\Parser;
use RuntimeException;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class MessageBench
{
    private const string HEADER = "\x12\x34\x81\x80";

    private const string QUESTION = "\x07example\x03com\x00\x00\x01\x00\x01";

    private string $name = '';

    private string $addresses = '';

    private string $txt = '';

    private Decoder $amphp;

    public int $answers = 0;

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
        $this->amphp = new DecoderFactory()->create();
        $this->addresses = self::message(1, ["\xc0\x00\x02\x01", "\xc0\x00\x02\x02"]);
        $this->txt = self::message(16, array_fill(0, 20, "\x28" . str_repeat('abcdefghij', 4)));

        if (\strlen($this->addresses) !== 61 || \strlen($this->txt) !== 1_089) {
            throw new RuntimeException('The benchmark messages are not 61 and 1,089 bytes long.');
        }
    }

    public function benchDecodeAddresses(): void
    {
        $this->answers = $this->decode($this->addresses);
    }

    public function benchDecodeTxt(): void
    {
        $this->answers = $this->decode($this->txt);
    }

    private function decode(string $bytes): int
    {
        return match ($this->name) {
            'psr-components' => \count(PsrDecoder::message($bytes)->answers),
            'amphp' => \count($this->amphp->decode($bytes)->getAnswerRecords()),
            'react' => \count(new Parser()->parseMessage($bytes)->answers),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    /** @param list<string> $answers */
    private static function message(int $type, array $answers): string
    {
        $message = self::HEADER . pack('nnnn', 1, \count($answers), 0, 0) . self::QUESTION;

        foreach ($answers as $data) {
            $message .= "\xc0\x0c" . pack('nnNn', $type, 1, 300, \strlen($data)) . $data;
        }

        return $message;
    }
}
