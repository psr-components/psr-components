<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Message\Exceptions\InvalidUri;
use PsrComponents\Http\Message\Uri;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $outcome = static function (Closure $build): array|string {
        try {
            $uri = $build();
        } catch (InvalidUri $exception) {
            return [$exception->value, $exception->component, $exception->getMessage()];
        }

        return [$uri->__serialize(), (string) $uri, $uri->getAuthority(), $uri->getPort(), $uri->getPath()];
    };

    foreach ([$input, 'https://' . $input, 'http://' . $input . '/'] as $candidate) {
        $fast = $outcome(static fn(): Uri => new Uri($candidate));
        $full = $outcome(static function () use ($candidate): Uri {
            $uri = new ReflectionClass(Uri::class)->newInstanceWithoutConstructor();
            (fn() => $this->parse($candidate))->call($uri);

            return $uri;
        });

        if ($fast !== $full) {
            throw new LogicException('The regular-expression fast path and the RFC 3986 parser disagree on ' . json_encode($candidate) . '.');
        }
    }
});
$config->setAllowedExceptions([]);
$config->setMaxLen(1024);
