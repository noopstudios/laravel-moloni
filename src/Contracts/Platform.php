<?php

namespace Noop\Moloni\Contracts;

use Noop\Moloni\Data\RemoteDocument;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Exceptions\MoloniException;

/**
 * The Moloni platform this installation issues through (`moloni.platform`), one per installation.
 *
 * The package keeps the fiscal state (rows, locks, insert_sent_at, balances, events, recovery);
 * the platform makes the remote calls and is the only code that knows its payloads, rows, status
 * codes and ids. Resolve it from the container where it is used, never hold it in a singleton: it
 * works with the settings of the current request or job.
 *
 * Failures are MoloniExceptions with the FailureType that says what may have happened; the messages
 * the platform gave are in its errors, as strings or as arrays with a "description" (or "code").
 */
interface Platform
{
    /** The value of invoice_documents.platform for the documents it issues. */
    public function key(): string;

    /**
     * Reads a document back after it was issued or cancelled.
     *
     * @throws MoloniException When the platform has no such document (Validation) or cannot be read.
     */
    public function document(DocumentType $type, int $documentId): RemoteDocument;

    /**
     * Cancels a document, with the reason.
     *
     * @throws MoloniException When it is refused, e.g. already cancelled or another document depends on it (Validation), or the outcome is uncertain (Unknown).
     */
    public function cancel(DocumentType $type, int $documentId, string $reason): void;

    /**
     * A fresh link to the document's PDF, never to be stored.
     *
     * @throws MoloniException Also when the platform gives no links, only bytes (Validation).
     */
    public function pdfLink(DocumentType $type, int $documentId): string;

    /**
     * The bytes of the document's PDF.
     *
     * @throws MoloniException
     */
    public function pdfBytes(DocumentType $type, int $documentId): string;
}
