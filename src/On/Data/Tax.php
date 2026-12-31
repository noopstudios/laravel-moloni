<?php

namespace Noop\Moloni\On\Data;

/** $rate is a percentage, e.g. 23; $fiscalZone is in upper case; $type is Moloni ON's own (1 on VAT). */
final readonly class Tax
{
    public function __construct(public int $id, public string $name, public float $rate, public string $fiscalZone, public int $type, public bool $isDefault) {}
}
