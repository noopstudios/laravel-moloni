<?php

namespace Noop\Moloni\Data;

/**
 * A document as the platform shows it when read back. What cannot be read is null, never an error.
 */
final readonly class RemoteDocument
{
    /**
     * @param  string|null  $number  "{series}/{number}", e.g. "GR/8".
     * @param  int|null  $totalCents  Its total with VAT.
     * @param  bool  $cancelled  True only when the platform shows it cancelled.
     * @param  int|null  $appliedCents  What a credit note took off the debt of the document it credits, where the platform decides it.
     */
    public function __construct(
        public ?string $number,
        public ?int $totalCents,
        public bool $cancelled,
        public ?int $appliedCents = null,
    ) {}
}
