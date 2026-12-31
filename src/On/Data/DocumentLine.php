<?php

namespace Noop\Moloni\On\Data;

use Noop\Moloni\On\Row;

final readonly class DocumentLine
{
    public const FIELDS = 'documentProductId productId name summary ordering qty price discount exemptionReason relatedDocumentId relatedDocumentProductId taxes { taxId value }';

    /**
     * @param  string  $unitNetPrice  With 5 decimals, before the discount.
     * @param  float  $discount  Percentage; the package never sends one.
     * @param  list<LineTax>  $taxes
     */
    public function __construct(
        public int $id,
        public int $productId,
        public string $name,
        public string $summary,
        public float $quantity,
        public string $unitNetPrice,
        public float $discount,
        public array $taxes,
        public ?string $exemptionReason,
        public ?int $originDocumentId,
        public ?int $originLineId,
    ) {}

    public static function fromRow(Row $row): self
    {
        return new self(
            id: $row->int('documentProductId'),
            productId: $row->int('productId'),
            name: $row->string('name'),
            summary: $row->nullableString('summary') ?? '',
            quantity: $row->float('qty'),
            unitNetPrice: $row->price('price'),
            discount: $row->float('discount'),
            taxes: array_map(fn (Row $tax) => new LineTax($tax->nullableInt('taxId'), $tax->float('value')), $row->rows('taxes')),
            exemptionReason: $row->nullableString('exemptionReason'),
            originDocumentId: $row->nullableInt('relatedDocumentId'),
            originLineId: $row->nullableInt('relatedDocumentProductId'),
        );
    }
}
