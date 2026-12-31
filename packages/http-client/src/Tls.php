<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

use PsrComponents\Http\Client\Exceptions\InvalidOption;

final readonly class Tls
{
    public bool $verify;

    public function __construct(public ?string $caFile = null, public ?string $caPath = null, public bool $legacy = false)
    {
        if ($caFile !== null && !is_file($caFile)) {
            throw new InvalidOption('caFile', sprintf('points to %s, which does not exist. Pass the path of a PEM file of trusted certificates', $caFile));
        }

        if ($caPath !== null && !is_dir($caPath)) {
            throw new InvalidOption('caPath', sprintf('points to %s, which does not exist. Pass the path of a directory of trusted certificates', $caPath));
        }

        $this->verify = true;
    }

    public static function insecure(bool $legacy = false): self
    {
        return clone(new self(legacy: $legacy), ['verify' => false]);
    }
}
