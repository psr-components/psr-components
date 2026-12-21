<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use LogicException;

/**
 * @internal
 */
final class Hkdf
{
    public static function extract(string $hash, string $salt, string $ikm): string
    {
        return hash_hmac($hash, $ikm, $salt, true);
    }

    public static function expand(string $hash, string $prk, string $info, int $length): string
    {
        $hashLength = \strlen(hash($hash, '', true));

        if ($length > 255 * $hashLength) {
            throw new LogicException('HKDF output cannot exceed 255 hash blocks.');
        }

        $output = '';
        $block = '';

        for ($counter = 1; \strlen($output) < $length; ++$counter) {
            $block = hash_hmac($hash, $block . $info . pack('C', $counter), $prk, true);
            $output .= $block;
        }

        return substr($output, 0, $length);
    }

    public static function expandLabel(string $hash, string $secret, string $label, string $context, int $length): string
    {
        $fullLabel = 'tls13 ' . $label;

        if (\strlen($fullLabel) > 255 || \strlen($context) > 255 || $length > 65_535) {
            throw new LogicException(\sprintf('HKDF-Expand-Label takes a label of at most 255 bytes with its "tls13 " prefix (not %d), a context of at most 255 bytes (not %d) and a length of at most 65535 (not %d).', \strlen($fullLabel), \strlen($context), $length));
        }
        $info = pack('n', $length)
            . pack('C', \strlen($fullLabel)) . $fullLabel
            . pack('C', \strlen($context)) . $context;

        return self::expand($hash, $secret, $info, $length);
    }

    public static function deriveSecret(string $hash, string $secret, string $label, string $transcriptHash): string
    {
        return self::expandLabel($hash, $secret, $label, $transcriptHash, \strlen($transcriptHash));
    }
}
