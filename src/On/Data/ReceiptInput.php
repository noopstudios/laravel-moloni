<?php

namespace Noop\Moloni\On\Data;

use InvalidArgumentException;

/**
 * A receipt to create in Moloni ON.
 */
final readonly class ReceiptInput
{
    /**
     * @param  array<int, int>  $settledCents  Id of each document it settles => cents paid of it.
     */
    public function __construct(
        public int $documentSetId,
        public int $customerId,
        public string $reference,
        public array $settledCents,
        public PaymentInput $payment,
        public string $notes = '',
    ) {
        if ($settledCents === [] || min($settledCents) <= 0) {
            throw new InvalidArgumentException('A receipt must settle a positive amount of each of its documents.');
        }

        // Moloni ON does not check it.
        if (array_sum($settledCents) !== $payment->cents) {
            throw new InvalidArgumentException('The payment of a receipt must equal what it settles.');
        }
    }
}
