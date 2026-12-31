<?php

namespace Noop\Moloni\Data;

/**
 * What the platform knows of a document whose insert may have been applied: proven absent (it may
 * be issued), exactly one document that is certainly it, or anything else, for a person to decide.
 */
final readonly class Reconciliation
{
    private function __construct(
        public ?int $documentId = null,
        public ?string $number = null,
        public ?string $inconclusive = null,
        public ?int $appliedCents = null,
        public ?int $customerId = null,
        public ?string $customerNumber = null,
    ) {}

    public static function absent(): self
    {
        return new self;
    }

    /**
     * @param  string|null  $number  "{series}/{number}", e.g. "GR/8".
     * @param  int|null  $appliedCents  See RemoteDocument.
     * @param  int|null  $customerId  The customer the document was issued to.
     */
    public static function found(int $documentId, ?string $number, ?int $appliedCents = null, ?int $customerId = null, ?string $customerNumber = null): self
    {
        return new self(documentId: $documentId, number: $number, appliedCents: $appliedCents, customerId: $customerId, customerNumber: $customerNumber);
    }

    /**
     * @param  string  $reason  Translated: it stays on the document for whoever checks it.
     */
    public static function inconclusive(string $reason): self
    {
        return new self(inconclusive: $reason);
    }
}
