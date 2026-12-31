<?php

namespace Noop\Moloni\On\Data;

/** $iso is in upper case. */
final readonly class Language
{
    public function __construct(public int $id, public string $iso, public string $name) {}
}
