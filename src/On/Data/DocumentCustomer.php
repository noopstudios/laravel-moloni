<?php

namespace Noop\Moloni\On\Data;

/** The customer as printed on a document; its number and VAT are in the header. */
final readonly class DocumentCustomer
{
    public function __construct(public ?string $name, public ?string $address, public ?string $zipCode, public ?string $city) {}
}
