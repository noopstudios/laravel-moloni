<?php

namespace Noop\Moloni\On\Data;

use InvalidArgumentException;
use Noop\Moloni\On\OnAmounts;

/**
 * A pro-forma, invoice, invoice-receipt or credit note to create in Moloni ON. Its date is not
 * asked for: the client dates every document at the moment it sends it.
 */
final readonly class DocumentInput
{
    /**
     * @param  string  $reference  The package's own reference, by which a lost document is found again.
     * @param  array<LineInput>  $lines
     * @param  string|null  $dueDate  Y-m-d; required on a pro-forma and an invoice, not sent on a credit note.
     * @param  int|null  $maturityDateId  Not sent on a credit note.
     * @param  string|null  $yourReference  The customer's; ON cuts it at 250 characters in silence.
     */
    public function __construct(
        public int $documentSetId,
        public int $customerId,
        public string $reference,
        public array $lines,
        public ?string $dueDate = null,
        public ?int $maturityDateId = null,
        public string $notes = '',
        public ?string $yourReference = null,
    ) {
        if ($lines === []) {
            throw new InvalidArgumentException('A document needs at least one line.');
        }
    }

    public function amounts(): OnAmounts
    {
        return OnAmounts::sum(array_map(fn (LineInput $line) => $line->amounts(), $this->lines));
    }
}
