<?php

namespace Noop\Moloni\Contracts;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Noop\Moloni\Data\AdoptableDocument;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\Reconciliation;
use Noop\Moloni\Data\RemoteDocument;
use Noop\Moloni\Enums\CatalogList;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Models\InvoiceDocument;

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
     * The VAT of one line in cents, as the platform computes it, half up. A document's total is
     * the sum of its lines' bases, each rounded to cents, and of these.
     *
     * Classic rounds the tax: r(tax). Moloni ON rounds the line with its tax: r(base + tax) - r(base).
     *
     * @param  BigDecimal  $base  quantity × unit price, not rounded.
     * @param  BigDecimal  $tax  The base × the VAT rate, not rounded.
     */
    public function lineTaxCents(BigDecimal $base, BigDecimal $tax): int;

    /**
     * Refuses (Validation) a request the platform could never issue as asked, before it is frozen.
     * It reads nothing from the platform.
     *
     * @param  string  $reference  What is sent as the package's reference.
     *
     * @throws MoloniException
     */
    public function assertRequestable(string $reference, InvoiceData $invoice): void;

    /**
     * Resolves what the document needs (customer, products, taxes) and builds what insert() sends,
     * from the row's frozen request. Nothing of the document itself is written.
     *
     * It sets customer_id, customer_number and due_at on the row as it learns them, without saving:
     * the caller keeps them even when a later step fails.
     *
     * A credit note is associated with its origin for the value the platform expects: classic takes
     * what the credit note takes off the origin's debt (the frozen applied_cents), Moloni ON the
     * credit note's total.
     *
     * @param  CarbonImmutable  $today  The day of the document, at midnight in Portugal's calendar. A platform that orders documents by time, as Moloni ON does, sets the time itself when it sends.
     * @return array<string, mixed> Only for insert(): its shape is the platform's own.
     *
     * @throws MoloniException
     */
    public function prepare(InvoiceDocument $document, CarbonImmutable $today): array;

    /**
     * Issues what prepare() built and returns the document's id. Never retried by the platform: an
     * outcome it cannot be sure of, also a confirmation without an id, is Unknown.
     *
     * @param  array<string, mixed>  $prepared
     *
     * @throws MoloniException Transient only when nothing was issued for certain: nothing was sent, or it was refused for a reason that passes by itself. The caller sends it again.
     */
    public function insert(DocumentType $type, array $prepared): int;

    /**
     * Looks for a document whose earlier insert may have been applied, before it is sent (again).
     * It only reads: the caller records the result.
     *
     * What cannot be read, or could be the document without being certainly it (another customer or
     * total, more than one candidate), is inconclusive, never absent. A candidate recorded on
     * another local row (e.g. the document a reissue superseded) is not this one.
     *
     * @param  Closure(int): bool  $recordedElsewhere  Whether a document id is recorded on another local row.
     *
     * @throws MoloniException When the platform cannot be read.
     */
    public function reconcile(InvoiceDocument $document, Closure $recordedElsewhere): Reconciliation;

    /**
     * How long after an insert was sent an "absent" of reconcile() proves it was not applied: 0
     * when the lookup shows a document as soon as the insert that made it ends. Until then nothing
     * is sent again; a document that is found counts at once.
     */
    public function absenceProvenAfterSeconds(): int;

    /**
     * Reads a document back after it was issued or cancelled.
     *
     * @throws MoloniException When the platform has no such document (Validation) or cannot be read.
     */
    public function document(DocumentType $type, int $documentId): RemoteDocument;

    /**
     * A document issued outside the package, to adopt it. Refuses (Validation) one of another type
     * or company, a draft or a cancelled one, and a receipt or credit note whose associations
     * cannot be read (a receipt settles at least one document, a credit note exactly one).
     *
     * @throws MoloniException
     */
    public function adoptable(DocumentType $type, int $documentId, int $companyId): AdoptableDocument;

    /**
     * Cancels a document, with the reason.
     *
     * @throws MoloniException When it is refused, e.g. already cancelled or another document depends on it (Validation), or the outcome is uncertain (Unknown).
     */
    public function cancel(DocumentType $type, int $documentId, string $reason): void;

    /** Whether pdfLink() has links to give; otherwise only pdfBytes() serves the PDF. */
    public function hasPdfLinks(): bool;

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

    /**
     * What is wrong with what is configured: the login, the company and every configured id must
     * exist in the platform, and every value must be well formed. Settings left empty are not
     * problems. Reads the platform anew, so only for explicit actions.
     *
     * @return list<string> One translated message per problem.
     */
    public function settingsProblems(): array;

    /**
     * Whether the list is read for the configured company, so not before there is one.
     */
    public function listNeedsCompany(CatalogList $list): bool;

    /**
     * A list to choose settings from, cached: the value to store in the settings => its label.
     *
     * @return array<int|string, string>
     *
     * @throws MoloniException
     */
    public function catalogOptions(CatalogList $list): array;

    /** Makes the next reads of the lists ask the platform again. */
    public function flushCatalog(): void;
}
