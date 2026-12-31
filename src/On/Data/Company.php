<?php

namespace Noop\Moloni\On\Data;

final readonly class Company
{
    public function __construct(public int $id, public string $name, public ?string $vat, public ?int $countryId) {}
}
