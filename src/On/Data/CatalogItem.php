<?php

namespace Noop\Moloni\On\Data;

/** A document set, payment method, measurement unit or product category. */
final readonly class CatalogItem
{
    public function __construct(public int $id, public string $name) {}
}
