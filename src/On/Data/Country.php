<?php

namespace Noop\Moloni\On\Data;

/** $iso is in upper case. */
final readonly class Country
{
    public function __construct(public int $id, public string $iso, public ?string $name, public int $languageId) {}
}
