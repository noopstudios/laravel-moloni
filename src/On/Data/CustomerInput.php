<?php

namespace Noop\Moloni\On\Data;

use InvalidArgumentException;

/**
 * A customer to create or update in Moloni ON. A null is not sent, so an update leaves it as it is.
 */
final readonly class CustomerInput
{
    /** Moloni ON cuts a longer number in silence, and then no longer finds the customer by it. */
    public const MAX_NUMBER_LENGTH = 30;

    /**
     * @param  string|null  $vat  As Noop\Moloni\Support\Vat::normalize() returns it: with a PT prefix
     *                            ON takes it for another tax number.
     */
    public function __construct(
        public string $number,
        public string $name,
        public int $countryId,
        public int $languageId,
        public ?string $vat = null,
        public ?string $email = null,
        public ?string $address = null,
        public ?string $zipCode = null,
        public ?string $city = null,
    ) {
        if ($number === '' || mb_strlen($number) > self::MAX_NUMBER_LENGTH) {
            throw new InvalidArgumentException('A Moloni ON customer number must have between 1 and '.self::MAX_NUMBER_LENGTH.' characters.');
        }
    }

    /**
     * @return array<string, int|string>
     */
    public function payload(): array
    {
        return array_filter(get_object_vars($this), fn (int|string|null $value) => $value !== null);
    }
}
