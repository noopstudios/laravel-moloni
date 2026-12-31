<?php

namespace Noop\Moloni\Actions;

use Illuminate\Support\Facades\Event;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Events\DocumentFailed;
use Noop\Moloni\Events\DocumentIssued;
use Noop\Moloni\Models\InvoiceDocument;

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

        $this->adopt($document, $result->documentId, $result->number);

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
        $reissued = InvoiceDocument::query()
            ->where('platform', $document->platform)
            ->where('company_id', $document->company_id)
            ->where('type', $document->type)
            ->where('reference', $document->reference)
            ->where('status', DocumentStatus::Superseded)
            ->whereNull('document_id')
            ->whereKeyNot($document->getKey())
            ->whereNotNull('insert_sent_at')
            ->orderByDesc('insert_sent_at')
            ->first()?->insert_sent_at;
        $sentAt = collect([$uncertain, $reissued])->filter()->max();

        return $sentAt === null ? 0 : max(0, (int) ceil(now()->diffInSeconds($sentAt->copy()->addSeconds($window), absolute: false)));
    }

    private function adopt(InvoiceDocument $document, int $documentId, ?string $documentNumber): void
    {
        $document->fill([
            'status' => DocumentStatus::Issued,
            'document_id' => $documentId,
            'document_number' => $documentNumber,
            'issued_at' => now(),
            'error_type' => null,
            'error_message' => null,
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
