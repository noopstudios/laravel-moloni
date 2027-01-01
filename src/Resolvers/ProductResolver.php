<?php

namespace Noop\Moloni\Resolvers;

use Noop\Moloni\Catalog\MoloniProducts;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;

/**
 * Turns an invoice line into the Moloni product to issue it with, creating a service product
 * for a reference Moloni does not know yet.
 *
 * Bound per scope: references resolved here are remembered for the request or job only.
 */
class ProductResolver
{
    /** @var array<string, int> Normalised reference => product_id. */
    private array $resolved = [];

    public function __construct(
        private readonly MoloniProducts $products,
        private readonly MoloniSettings $settings,
    ) {}

    public function resolve(InvoiceLine $line): int
    {
        if ($line->productId !== null) {
            return $line->productId;
        }

        // Moloni holds references unique regardless of case and surrounding spaces.
        $reference = trim((string) $line->reference);

        if ($reference === '') {
            return $this->settings->default_product_id
                ?? throw new MoloniException(Message::get('The line ":line" has no product or reference, and no default product is configured.', ['line' => $line->name]), FailureType::Validation);
        }

        return $this->resolved[mb_strtolower($reference)] ??= $this->find($reference) ?? $this->create($line, $reference);
    }

    private function find(string $reference): ?int
    {
        return $this->products->findByReference($reference)?->id;
    }

    private function create(InvoiceLine $line, string $reference): int
    {
        $categoryId = $this->settings->default_category_id
            ?? throw new MoloniException(Message::get('No default product category is configured, so the product :reference cannot be created.', ['reference' => $reference]), FailureType::Validation);

        return $this->products->insert($line, $reference, $categoryId);
    }
}
