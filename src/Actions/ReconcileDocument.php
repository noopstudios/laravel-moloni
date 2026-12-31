<?php

namespace Noop\Moloni\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\Reconciliation;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Events\DocumentFailed;
use Noop\Moloni\Events\DocumentIssued;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Support\Message;

/**
 * Looks in Moloni for the document before every insert, so a document whose earlier insert was
 * applied (a lost response, a reissue of an unconfirmed document) is never sent again.
 *
 * The platform says what it has (Platform::reconcile()): nothing that could be the document, which
 * may then be issued; exactly the document, which is adopted; or anything else, and the row is left
 * Unknown for a person to decide. A document that a lost one of another invoiceable may have left
 * is not adopted either.
 *
 * A pro-forma or receipt whose insert was never sent (insert_sent_at null) is not looked for: it
 * cannot exist in Moloni.
 */
class ReconcileDocument
{
    public const AMBIGUOUS = 'ambiguous_reconciliation';

    /**
     * True when the row is settled (adopted, or left Unknown); false when Moloni has nothing that
     * could be this document. A failed read throws, leaving the row as it was.
     */
    public function __invoke(InvoiceDocument $document): bool
    {
        // Never sent, so it cannot exist in Moloni: it is issued. Pro-formas of one invoiceable
        // share the reference and could be taken for a sibling's document; classic receipts have none.
        if (in_array($document->type, [DocumentType::Receipt, DocumentType::Proforma], true) && $document->insert_sent_at === null) {
            return false;
        }

        $result = app(Platform::class)->reconcile($document, fn (int $documentId) => $this->recordedElsewhere($document, $documentId));

        if ($result->inconclusive !== null) {
            $this->leaveUnknown($document, $result->inconclusive);

            return true;
        }

        if ($result->documentId === null) {
            return false;
        }

        // Asked after the lookup: a row is marked as sent before its document can be in Moloni.
        if ($this->mayBelongToAnother($document, $result->customerId)) {
            $this->leaveUnknown($document, Message::get('Moloni has a document with the reference :reference that may be the unconfirmed one of another request with the same reference; reconcile that one first, or check them in Moloni.', ['reference' => $document->reference]));

            return true;
        }

        $this->adopt($document, $result);

        return true;
    }

    /**
     * How many seconds are left until Moloni not having the document proves it may be sent, counted
     * from the last insert whose outcome is uncertain: this row's, or that of the document it
     * reissues, which has the same reference. A refused insert issued nothing, so it never waits.
     * Read it before looking: the lookup must start after the wait, not end after it.
     */
    public function secondsUntilAbsenceIsProven(InvoiceDocument $document): int
    {
        $window = app(Platform::class)->absenceProvenAfterSeconds();

        if ($window === 0) {
            return 0;
        }

        $uncertain = in_array($document->status, [DocumentStatus::Issuing, DocumentStatus::Unknown], true) ? $document->insert_sent_at : null;
        $reissued = $this->lostPredecessor($document)?->insert_sent_at;
        $sentAt = collect([$uncertain, $reissued])->filter()->max();

        return $sentAt === null ? 0 : max(0, (int) ceil(now()->diffInSeconds($sentAt->copy()->addSeconds($window), absolute: false)));
    }

    /**
     * Whether a document this one reissues may be in Moloni: its insert was sent and its outcome was
     * never known. Giving up on this one before a lookup answers must then leave it Unknown, never
     * Failed, which would let another request issue the same invoice again.
     */
    public function mayExistAsPredecessor(InvoiceDocument $document): bool
    {
        return $this->lostPredecessor($document) !== null;
    }

    /**
     * To be called once the lookup found nothing after secondsUntilAbsenceIsProven(): neither this
     * invoice nor those it reissues are in Moloni, so none of them can own a document found there
     * later. One of another document set was not looked for, and keeps its mark. Pro-formas and
     * receipts are only looked for while they have theirs.
     */
    public function markAbsent(InvoiceDocument $document): void
    {
        if (! in_array($document->type, [DocumentType::Invoice, DocumentType::InvoiceReceipt], true)) {
            return;
        }

        InvoiceDocument::query()
            ->whereKey($this->lostPredecessors($document)->where('document_set_id', $document->document_set_id)->modelKeys())
            ->update(['insert_sent_at' => null]);
        $document->insert_sent_at = null;
        $document->save();
    }

    private function lostPredecessor(InvoiceDocument $document): ?InvoiceDocument
    {
        // Not by document set: before 0.3 a lost document could be reissued in another one.
        return $this->lostPredecessors($document)->sortByDesc('insert_sent_at')->first();
    }

    /**
     * @return Collection<int, InvoiceDocument>
     */
    private function lostPredecessors(InvoiceDocument $document): Collection
    {
        return $this->sentWithoutId($document)
            ->filter(fn (InvoiceDocument $other) => $other->status === DocumentStatus::Superseded && self::sameInvoiceable($other, $document));
    }

    /**
     * Whether the document found, issued to $customerId, may be the lost one of another invoiceable:
     * another row with the reference, in the document set, was sent for that customer and is still
     * unresolved. Credit notes are told apart by the document they credit, already verified.
     */
    private function mayBelongToAnother(InvoiceDocument $document, ?int $customerId): bool
    {
        $credited = fn (InvoiceDocument $row) => data_get($row->payload, 'credit.moloni_document_id');

        return $this->sentWithoutId($document)
            ->contains(fn (InvoiceDocument $other) => $other->document_set_id === $document->document_set_id
                && in_array($other->status, [DocumentStatus::Issuing, DocumentStatus::Unknown, DocumentStatus::Superseded], true)
                && ! self::sameInvoiceable($other, $document)
                && ($customerId === null || $other->customer_id === null || $other->customer_id === $customerId)
                && $credited($other) === $credited($document)
                && ($other->status !== DocumentStatus::Superseded || ! $this->replaced($other)));
    }

    /**
     * Whether a document requested since this one was sent has a Moloni id: it looked for this one
     * first. Ids do not tell the order, as a retried document is sent after newer ones.
     */
    private function replaced(InvoiceDocument $superseded): bool
    {
        return $this->sameRequest($superseded)->contains(fn (InvoiceDocument $other) => $other->document_id !== null
            && $other->document_set_id === $superseded->document_set_id
            && self::sameInvoiceable($other, $superseded)
            && $other->created_at >= $superseded->insert_sent_at);
    }

    private static function sameInvoiceable(InvoiceDocument $a, InvoiceDocument $b): bool
    {
        return $a->invoiceable_type === $b->invoiceable_type && (string) $a->invoiceable_id === (string) $b->invoiceable_id;
    }

    /**
     * The other rows that may have left a document in Moloni that is not recorded.
     *
     * @return Collection<int, InvoiceDocument>
     */
    private function sentWithoutId(InvoiceDocument $document): Collection
    {
        return $this->sameRequest($document)->filter(fn (InvoiceDocument $other) => $other->document_id === null && $other->insert_sent_at !== null);
    }

    /**
     * The other rows whose document would be looked for by the same reference. Read from the primary
     * database, as a replica may not have what another worker just wrote; and compared again here, as
     * MySQL's collations take "#ABC" for "#abc".
     *
     * @return Collection<int, InvoiceDocument>
     */
    private function sameRequest(InvoiceDocument $document): Collection
    {
        return InvoiceDocument::query()
            ->useWritePdo()
            ->where('platform', $document->platform)
            ->where('company_id', $document->company_id)
            ->where('type', $document->type)
            ->where('reference', $document->reference)
            ->whereKeyNot($document->getKey())
            ->get()
            ->filter(fn (InvoiceDocument $other) => $other->reference === $document->reference);
    }

    /**
     * What a credit note took off the debt of the document it credits, when that is not what was
     * counted for it: the message to flag it with. Null when it is, or the platform does not say.
     */
    public static function appliedMismatch(InvoiceDocument $document, ?int $appliedCents): ?string
    {
        $expected = data_get($document->payload, 'credit.applied_cents');

        if ($appliedCents === null || $appliedCents === $expected) {
            return null;
        }

        return Message::get('Moloni took :moloni off the debt of the credited document instead of :expected.', [
            'moloni' => number_format($appliedCents / 100, 2, '.', ''),
            'expected' => is_int($expected) ? number_format($expected / 100, 2, '.', '') : '?',
        ]);
    }

    private function adopt(InvoiceDocument $document, Reconciliation $found): void
    {
        $mismatch = self::appliedMismatch($document, $found->appliedCents);
        $document->fill([
            'status' => DocumentStatus::Issued,
            'document_id' => $found->documentId,
            'document_number' => $found->number,
            // The document's own: another customer of Moloni can have the same tax number.
            'customer_id' => $found->customerId ?? $document->customer_id,
            'customer_number' => $found->customerNumber ?? $document->customer_number,
            'issued_at' => now(),
            'error_type' => $mismatch === null ? null : IssueDocument::TOTAL_MISMATCH,
            'error_message' => $mismatch,
        ])->save();
        Event::dispatch(new DocumentIssued($document));
    }

    private function leaveUnknown(InvoiceDocument $document, string $message): void
    {
        $document->fill([
            'status' => DocumentStatus::Unknown,
            'error_type' => self::AMBIGUOUS,
            'error_message' => $message,
        ])->save();
        Event::dispatch(new DocumentFailed($document));
    }

    private function recordedElsewhere(InvoiceDocument $document, int $documentId): bool
    {
        return InvoiceDocument::query()
            ->useWritePdo()
            ->where('platform', $document->platform)
            ->where('company_id', $document->company_id)
            ->where('document_id', $documentId)
            ->whereKeyNot($document->getKey())
            ->exists();
    }
}
