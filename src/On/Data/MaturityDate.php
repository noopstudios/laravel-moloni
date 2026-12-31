<?php

namespace Noop\Moloni\On\Data;

final readonly class MaturityDate
{
    public function __construct(public int $id, public string $name, public int $days) {}
}
