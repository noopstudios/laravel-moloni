<?php

namespace Noop\Moloni\On\Data;

final readonly class LineTax
{
    /**
     * @param  float  $rate  Percentage, e.g. 23.
     */
    public function __construct(public ?int $taxId, public float $rate) {}
}
