<?php

namespace Noop\Moloni\On\Data;

use Carbon\CarbonImmutable;

final readonly class PaymentInput
{
    /**
     * @param  CarbonImmutable|null  $paidAt  The moment of the document when null, which an
     *                                        invoice-receipt requires. On a receipt, not before the
     *                                        newest document it pays.
     */
    public function __construct(public int $paymentMethodId, public int $cents, public ?string $notes = null, public ?CarbonImmutable $paidAt = null) {}
}
