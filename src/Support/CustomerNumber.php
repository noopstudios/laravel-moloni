<?php

namespace Noop\Moloni\Support;

use Carbon\CarbonInterface;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;

/**
 * The number a customer created by this application has in Moloni.
 */
final class CustomerNumber
{
    private const MAX_LENGTH = 20;

    /**
     * {prefix}{yy}-{key}, with F at the end for a final consumer. Moloni allows 20 characters; a
     * longer key is refused rather than cut, so two customers never share a number.
     *
     * @param  CarbonInterface|null  $sentAt  When it was sent, for a customer without a creation date; now when null.
     */
    public static function for(CustomerData $customer, ?CarbonInterface $sentAt = null): string
    {
        $prefix = config('moloni.prefix');

        if (! is_string($prefix) || trim($prefix) === '') {
            throw new MoloniException(Message::get('No customer number prefix is configured (moloni.prefix).'), FailureType::Validation);
        }

        if (trim($customer->key) === '') {
            throw new MoloniException(Message::get('The customer has no key to build its Moloni number from.'), FailureType::Validation);
        }

        $head = trim($prefix).($customer->createdAt ?? $sentAt ?? now())->format('y').'-';
        $suffix = Vat::isFinalConsumer($customer->vat) ? 'F' : '';
        $room = self::MAX_LENGTH - mb_strlen($head) - mb_strlen($suffix);

        if ($room < 1) {
            throw new MoloniException(Message::get('The prefix :prefix leaves no room for the customer key in a Moloni customer number.', ['prefix' => $prefix]), FailureType::Validation);
        }

        $key = trim($customer->key);

        if (mb_strlen($key) > $room) {
            throw new MoloniException(Message::get('The customer key :key is too long for a Moloni customer number: with the prefix :prefix it can have at most :room characters.', ['key' => $key, 'prefix' => $prefix, 'room' => $room]), FailureType::Validation);
        }

        return $head.$key.$suffix;
    }
}
