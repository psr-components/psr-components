<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Type;

final readonly class Raw implements RecordInterface
{
    private const array TYPED = [1 => A::class, 2 => Ns::class, 5 => Cname::class, 6 => Soa::class, 12 => Ptr::class, 15 => Mx::class, 16 => Txt::class, 28 => Aaaa::class, 33 => Srv::class, 35 => Naptr::class, 39 => Dname::class, 44 => Sshfp::class, 52 => Tlsa::class, 64 => Svcb::class, 65 => Svcb::class, 257 => Caa::class];

    /** @internal */
    public function __construct(
        #[Override]
        public string $name,
        #[Override]
        public int $type,
        #[Override]
        public int $ttl,
        #[Override]
        public string $data,
    ) {}

    public static function of(string $name, Type|int $type, string $data, int $ttl = 300): self
    {
        $type = $type instanceof Type ? $type->value : Fields::number('type', $type, 16);

        if (isset(self::TYPED[$type])) {
            throw new InvalidOption('type', \sprintf('is %d, which has a class of its own, %s', $type, self::TYPED[$type]));
        }

        return new self(Fields::name('name', $name), $type, Fields::ttl($ttl), Fields::data('data', $data));
    }
}
