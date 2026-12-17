<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

use PsrComponents\EventDispatcher\Listener;

trait SelfListening
{
    /** @var list<string> */
    public array $heard = [];

    #[Listener]
    public function onSelf(self $event): void
    {
        $this->heard[] = 'onSelf';
    }
}
