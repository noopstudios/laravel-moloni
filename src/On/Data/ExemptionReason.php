<?php

namespace Noop\Moloni\On\Data;

final readonly class ExemptionReason
{
    public function __construct(public string $code, public string $name) {}
}
