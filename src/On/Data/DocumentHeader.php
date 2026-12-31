<?php

namespace Noop\Moloni\On\Data;

use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\On\OnDocumentType;
use Noop\Moloni\On\Row;

/**
 * What Moloni ON tells of a document of any type.
 */
final readonly class DocumentHeader
{
    public const FIELDS = 'documentId documentTypeId documentSetId documentSetName number date status nullified ourReference entityVat entityNumber documentCalculationsMode totalValue reconciledValue remainingReconciledValue ... on DocumentWithCustomer { customerId }';

    /**
     * @param  DocumentType|null  $type  Null for a type the package does not issue.
     * @param  int|null  $number  Null on a draft.
     * @param  bool  $isClosed  False on a draft. A nullified document stays closed.
     * @param  string|null  $date  The instant ON holds, in UTC (ISO 8601).
     * @param  int|null  $calculationsMode  OnAmounts only applies to mode 1.
     * @param  int|null  $settledCents  Paid, credited or converted; ON does not count here what was
     *                                  credited of a document already paid.
     */
    public function __construct(
        public int $id,
        public int $typeId,
        public ?DocumentType $type,
        public ?int $documentSetId,
        public string $documentSetName,
        public ?int $number,
        public ?string $date,
        public bool $isClosed,
        public bool $isNullified,
        public ?string $reference,
        public ?int $customerId,
        public ?string $customerNumber,
        public ?string $vat,
        public ?int $calculationsMode,
        public int $totalCents,
        public ?int $settledCents,
        public ?int $outstandingCents,
    ) {}

    /** "series/number", as printed; null on a draft. */
    public function label(): ?string
    {
        return $this->number === null ? null : "{$this->documentSetName}/{$this->number}";
    }

    public static function fromRow(Row $row): self
    {
        return new self(
            id: $row->int('documentId'),
            typeId: $row->int('documentTypeId'),
            type: OnDocumentType::fromId($row->int('documentTypeId')),
            documentSetId: $row->nullableInt('documentSetId'),
            documentSetName: $row->string('documentSetName'),
            number: $row->nullableInt('number'),
            date: $row->nullableString('date'),
            isClosed: $row->int('status') === 1,
            isNullified: $row->bool('nullified'),
            reference: $row->nullableString('ourReference'),
            customerId: $row->nullableInt('customerId'),
            customerNumber: $row->nullableString('entityNumber'),
            vat: $row->nullableString('entityVat'),
            calculationsMode: $row->nullableInt('documentCalculationsMode'),
            totalCents: $row->cents('totalValue'),
            settledCents: $row->nullableCents('reconciledValue'),
            outstandingCents: $row->nullableCents('remainingReconciledValue'),
        );
    }
}
