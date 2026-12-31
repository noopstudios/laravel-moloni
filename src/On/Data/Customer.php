<?php

namespace Noop\Moloni\On\Data;

use Noop\Moloni\On\Row;

final readonly class Customer
{
    public const FIELDS = 'customerId number name vat email address zipCode city countryId languageId';

    public function __construct(
        public int $id,
        public string $number,
        public ?string $name,
        public ?string $vat,
        public ?string $email,
        public ?string $address,
        public ?string $zipCode,
        public ?string $city,
        public int $countryId,
        public ?int $languageId,
    ) {}

    public static function fromRow(Row $row): self
    {
        return new self(
            $row->int('customerId'),
            $row->string('number'),
            $row->nullableString('name'),
            $row->nullableString('vat'),
            $row->nullableString('email'),
            $row->nullableString('address'),
            $row->nullableString('zipCode'),
            $row->nullableString('city'),
            $row->int('countryId'),
            $row->nullableInt('languageId'),
        );
    }
}
