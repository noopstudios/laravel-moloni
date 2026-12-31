<?php

namespace Noop\Moloni\Data;

/**
 * The lines an existing credit note credits, as positions among its origin's lines.
 */
final readonly class CreditedLines
{
    /**
     * @param  list<string>  $originNames  The name of every line of the origin, in the platform's order.
     * @param  non-empty-list<array{index: int, quantity: float}>  $lines
     */
    public function __construct(
        public array $originNames,
        public array $lines,
    ) {}
}
