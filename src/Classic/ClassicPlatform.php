<?php

namespace Noop\Moloni\Classic;

use Noop\Moloni\Contracts\Platform;

/**
 * Classic Moloni (api.moloni.pt).
 */
class ClassicPlatform implements Platform
{
    public const KEY = 'classic';

    public function key(): string
    {
        return self::KEY;
    }
}
