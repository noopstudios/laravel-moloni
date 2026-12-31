<?php

namespace Noop\Moloni\Actions;

use Illuminate\Support\Facades\Event;
use Noop\Moloni\Contracts\Platform;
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
 * Unknown for a person to decide.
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

        $this->adopt($document, $result->documentId, $result->number, $result->appliedCents);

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

    private function lostPredecessor(InvoiceDocument $document): ?InvoiceDocument
    {
        return InvoiceDocument::query()
            ->where('platform', $document->platform)
            ->where('company_id', $document->company_id)
            ->where('type', $document->type)
            ->where('reference', $document->reference)
            ->where('status', DocumentStatus::Superseded)
            ->whereNull('document_id')
            ->whereKeyNot($document->getKey())
            ->whereNotNull('insert_sent_at')
            ->orderByDesc('insert_sent_at')
            ->first();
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

    private function adopt(InvoiceDocument $document, int $documentId, ?string $documentNumber, ?int $appliedCents): void
    {
        $mismatch = self::appliedMismatch($document, $appliedCents);
        $document->fill([
            'status' => DocumentStatus::Issued,
            'document_id' => $documentId,
            'document_number' => $documentNumber,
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
            ->where('platform', $document->platform)
            ->where('company_id', $document->company_id)
            ->where('document_id', $documentId)
            ->whereKeyNot($document->getKey())
            ->exists();
    }
}
