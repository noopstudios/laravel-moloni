<?php

namespace Noop\Moloni\On;

use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\On\Data\ProductInput;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;

/**
 * Finds or creates the Moloni ON product of an invoice line.
 */
class OnProducts
{
    public function __construct(
        private readonly OnClient $client,
        private readonly OnTaxes $taxes,
        private readonly MoloniSettings $settings,
    ) {}

    public function resolve(InvoiceLine $line): int
    {
        if ($line->productId !== null) {
            return $line->productId;
        }

        $reference = trim((string) $line->reference);

        if ($reference === '') {
            return $this->settings->default_product_id
                ?? throw new MoloniException(Message::get('The line ":line" has no product or reference, and no default product is configured.', ['line' => $line->name]), FailureType::Validation);
        }

        return $this->find($reference) ?? $this->create($line, $reference);
    }

    private function find(string $reference): ?int
    {
        $ids = array_column($this->client->productsByReference($reference), 'id');

        return $ids === [] ? null : min($ids);
    }

    private function create(InvoiceLine $line, string $reference): int
    {
        $categoryId = $this->settings->default_category_id
            ?? throw new MoloniException(Message::get('No default product category is configured, so the product :reference cannot be created.', ['reference' => $reference]), FailureType::Validation);
        $unitId = $this->settings->default_unit_id
            ?? throw new MoloniException(Message::get('No default measurement unit is configured, so the product :reference cannot be created.', ['reference' => $reference]), FailureType::Validation);
        $tax = $this->taxes->for($line);

        try {
            return $this->client->createProduct(new ProductInput($reference, $line->name, $line->unitNetPrice, $unitId, $categoryId, $tax?->id, $tax === null ? $line->exemptionReason : null));
        } catch (MoloniException $e) {
            // Lost response, or refused because another job created it meanwhile: look once, never
            // insert again blindly.
            return $this->findAgain($reference) ?? throw $e;
        }
    }

    private function findAgain(string $reference): ?int
    {
        try {
            return $this->find($reference);
        } catch (MoloniException) {
            return null;
        }
    }
}
