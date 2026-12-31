<?php

namespace Noop\Moloni\On\Data;

final readonly class Product
{
    public function __construct(public int $id, public string $reference, public string $name) {}
}
