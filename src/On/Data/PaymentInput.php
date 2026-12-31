<?php

namespace Noop\Moloni\On\Data;

final readonly class PaymentInput
{
    public function __construct(public int $paymentMethodId, public int $cents) {}
}
