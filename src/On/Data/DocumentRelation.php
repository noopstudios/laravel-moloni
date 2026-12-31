<?php

namespace Noop\Moloni\On\Data;

use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\On\OnDocumentType;
use Noop\Moloni\On\Row;

/**
 * A document related to the one read.
 */
final readonly class DocumentRelation
{
    /**
     * @param  bool  $isClosed  False on a draft.
     * @param  int  $valueCents  The value given to the relation.
     * @param  int  $appliedCents  What it took off the origin's debt: 0 for a credit note on a paid document.
     */
    public function __construct(
        public int $documentId,
        public int $typeId,
        public ?DocumentType $type,
        public bool $isClosed,
        public bool $isNullified,
        public int $valueCents,
        public int $appliedCents,
    ) {}

    /**
     * @param  string  $side  The key of the other document: relatedDocument or mainDocument.
     */
    public static function fromRow(Row $row, string $side): self
    {
        $other = $row->row($side);

        return new self(
            $other->int('documentId'),
            $other->int('documentTypeId'),
            OnDocumentType::fromId($other->int('documentTypeId')),
            $other->int('status') === 1,
            $other->bool('nullified'),
            $row->cents('value'),
            $row->cents('appliedValue'),
        );
    }
}
