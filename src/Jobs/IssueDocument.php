<?php

namespace Noop\Moloni\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Noop\Moloni\Actions\ReconcileDocument;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Events\DocumentFailed;
use Noop\Moloni\Events\DocumentIssued;
use Noop\Moloni\Exceptions\DocumentBeingProcessed;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Moloni;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;
use Throwable;

/**
 * Issues one document in Moloni from its frozen payload. A document must never be issued twice:
 *
 * - every run that is about to insert first looks for the document in Moloni (ReconcileDocument);
 * - the row moves to Issuing by compare-and-set and is committed before the insert is sent, and
 *   its Moloni id is saved right after;
 * - an insert whose outcome is uncertain leaves the row Unknown and is never retried here;
 * - after such an insert, not finding the document lets it be sent again only once the platform's
 *   absenceProvenAfterSeconds() have passed: until then the job is released.
 *
 * Failures before the insert (customer, products, taxes) are retried with backoff when Moloni may
 * answer differently later; the row's `attempts` (runs that tried to issue it) decides the last
 * attempt, so lock contention and re-dispatches never shorten the retries.
 *
 * Host requirements:
 * - the queue connection's `retry_after` must exceed the job timeout (120 s), or a running job is
 *   handed to a second worker;
 * - the cache store must support atomic locks and be shared by every worker (not `array`, not a
 *   per-server `file` store): the per-document lock is what keeps two runs apart;
 * - the worker must enforce the job timeout (the pcntl extension loaded, `--timeout` honoured), or a
 *   run can outlive its lock; as a last guard a run never sends the insert once it no longer owns
 *   the lock or has run for more than MAX_RUN_SECONDS (the row stays Issuing and is reconciled);
 * - DocumentIssued and DocumentFailed are dispatched at most once per outcome; a crash right after
 *   the state is saved loses the event, never the state.
 */
class IssueDocument implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TOTAL_MISMATCH = 'total_mismatch';

    public const READBACK_FAILED = 'readback_failed';

    public const COMPANY_CHANGED = 'company_changed';

    public const PLATFORM_CHANGED = 'platform_changed';

    public const JOB_FAILED = 'job_failed';

    /** Issued, but still not read back READBACK_HOURS after it was issued: no longer repaired automatically. */
    public const READBACK_ABANDONED = 'readback_abandoned';

    /** How long after issued_at a failed read-back keeps being repaired. */
    public const READBACK_HOURS = 24;

    /** Past this, a run never sends the insert: the lock (LOCK_SECONDS) must outlive the insert call. */
    public const MAX_RUN_SECONDS = 110;

    /** Longer than the timeout: a run never outlives its lock. */
    public const LOCK_SECONDS = 150;

    private const MAX_ERROR_LENGTH = 1000;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public int $timeout = 120;

    /** Bounds the unique lock, so a killed worker cannot keep moloni:recover from dispatching again. */
    public int $uniqueFor = 600;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public InvoiceDocument $document)
    {
        $connection = config('moloni.queue_connection');
        $this->onConnection(is_string($connection) ? $connection : null);
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->document->getKey();
    }

    /**
     * The lock every writer of a document's status takes: this job, Moloni::retry(),
     * Moloni::reissue(), Moloni::cancel() and Moloni::convert() (on the pro-forma).
     */
    public static function lockFor(InvoiceDocument $document): Lock
    {
        return Cache::lock('moloni-doc-'.$document->getKey(), self::LOCK_SECONDS);
    }

    /**
     * The lock Moloni::cancel() holds, besides the document's, while it cancels the document.
     */
    public static function cancelLockFor(InvoiceDocument $document): Lock
    {
        return Cache::lock('moloni-cancel-'.$document->getKey(), self::LOCK_SECONDS);
    }

    /**
     * Refuses (DocumentBeingProcessed) to create a document acting on $document (a receipt, credit
     * note or conversion) while it is being cancelled. The caller must already hold the row lock, so
     * a cancellation that starts later sees what this caller commits. Only the cancellation's own
     * lock counts: the document's lock is held by its issuing job too, also while DocumentIssued
     * listeners run.
     */
    public static function assertNotBeingCancelled(InvoiceDocument $document): void
    {
        $lock = self::cancelLockFor($document);

        if (! $lock->get()) {
            throw new DocumentBeingProcessed($document->document_number ?? $document->reference);
        }

        $lock->release();
    }

    public function handle(
        Platform $platform,
        ReconcileDocument $reconcile,
        MoloniSettings $settings,
    ): void {
        $startedAt = now()->toImmutable();
        $lock = self::lockFor($this->document);

        // Another run holds the document: it is working on it, and moloni:recover is the safety
        // net. Releasing would only spend one of this job's tries.
        if (! $lock->get()) {
            return;
        }

        try {
            $document = $this->document->fresh();

            if ($document !== null) {
                $this->issue($document, $platform, $reconcile, $settings, $lock, $startedAt);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Called by the queue when the job gives up (an exception on its last try, a timeout). It
     * skips a document another run holds. A Pending row with retries left stays for
     * moloni:recover (one without becomes what unsent() says); an Issuing one may exist in Moloni, so it becomes Unknown, never Failed,
     * unless its Moloni id is already saved: it exists, and moloni:recover finishes it by read-back.
     */
    public function failed(?Throwable $e): void
    {
        $lock = self::lockFor($this->document);

        if (! $lock->get()) {
            return;
        }

        try {
            $document = $this->document->fresh();

            if ($document === null) {
                return;
            }

            $message = $e instanceof MoloniException ? $this->message($e) : $this->jobFailedMessage($e);
            $errorType = $e instanceof MoloniException ? $e->type->value : self::JOB_FAILED;

            if ($document->status === DocumentStatus::Issuing && $document->document_id === null) {
                $this->settle($document, DocumentStatus::Unknown, $errorType, $message);
            } elseif ($document->status === DocumentStatus::Pending && $document->attempts >= $this->tries) {
                $this->settle($document, $this->unsent($document), $errorType, $message);
            }
        } finally {
            $lock->release();
        }
    }

    private function issue(
        InvoiceDocument $document,
        Platform $platform,
        ReconcileDocument $reconcile,
        MoloniSettings $settings,
        Lock $lock,
        CarbonImmutable $startedAt,
    ): void {
        if ($this->needsReadBack($document)) {
            // Issued, but its number and total were never read: only read, never insert.
            $this->repairReadBack($document, $platform, $settings);

            return;
        }

        if (! in_array($document->status, [DocumentStatus::Pending, DocumentStatus::Issuing, DocumentStatus::Unknown], true)) {
            return;
        }

        $requestedOn = $document->recordedPlatform();

        if ($platform->key() !== $requestedOn) {
            // As for another company, below.
            $this->settle(
                $document,
                $document->status === DocumentStatus::Pending ? $this->unsent($document) : DocumentStatus::Unknown,
                self::PLATFORM_CHANGED,
                Message::get('The document was requested on the Moloni platform :platform, which is no longer the configured platform.', ['platform' => $requestedOn]),
            );

            return;
        }

        if ($settings->companyIdOrNull() !== $document->company_id) {
            // Every read (reconciliation, read-back, resolvers) goes to the configured company, so a
            // document requested for another one could be looked for in the wrong place and sent twice.
            $this->settle(
                $document,
                $document->status === DocumentStatus::Pending ? $this->unsent($document) : DocumentStatus::Unknown,
                self::COMPANY_CHANGED,
                Message::get('The document was requested for Moloni company :company, which is no longer the configured company.', ['company' => (string) $document->company_id]),
            );

            return;
        }

        if ($document->document_id !== null) {
            // Inserted, but the job stopped before finishing: never insert again.
            $this->finish($document, $platform);

            return;
        }

        $document->attempts++;
        $document->save();

        try {
            $wait = $reconcile->secondsUntilAbsenceIsProven($document);

            if ($reconcile($document)) {
                return;
            }
        } catch (MoloniException $e) {
            $this->failBeforeInsert($document, $e, absentInMoloni: false);

            return;
        }

        if ($wait > 0) {
            // An earlier insert may still show up. Nothing changes on the row and the run does not
            // count; without a queue to come back from, moloni:recover or a new reconcile() does.
            $document->attempts--;
            $document->save();

            // Released, a job keeps its unique lock until it runs again. A sync queue never runs it
            // again: ending it instead lets the next dispatch in.
            if (! $this->job instanceof SyncJob) {
                $this->release($wait);
            }

            return;
        }

        $reconcile->markAbsent($document);

        try {
            $prepared = $platform->prepare($document, Moloni::today());
        } catch (MoloniException $e) {
            // The reconciliation just found nothing, so nothing of this document exists in Moloni.
            $this->failBeforeInsert($document, $e, absentInMoloni: true);

            return;
        }

        $document = $this->markIssuing($document);

        if ($document === null) {
            return;
        }

        if (! $this->stillHolds($lock, $startedAt)) {
            // The lock may already belong to another run. The row stays Issuing with no id, so the
            // next run reconciles before anything is sent.
            return;
        }

        // Committed on its own before the request leaves: from here on the document may exist in
        // Moloni, and a receipt is only looked for there once this is set.
        $sentBefore = $document->insert_sent_at;
        $document->insert_sent_at = now();
        $document->save();

        try {
            $documentId = $platform->insert($document->type, $prepared);
        } catch (MoloniException $e) {
            match ($e->type) {
                // Nothing was issued: the login failed before anything was sent, or the platform
                // refused it for a reason that passes by itself.
                FailureType::Transient => $this->failBeforeInsert($this->backToPending($document, $sentBefore), $e, absentInMoloni: true),
                FailureType::Unknown => $this->settle($document, DocumentStatus::Unknown, $e->type->value, $this->message($e)),
                default => $this->settle($document, DocumentStatus::Failed, $e->type->value, $this->message($e)),
            };

            return;
        } catch (Throwable $e) {
            $this->settle($document, DocumentStatus::Unknown, FailureType::Unknown->value, Message::get('The document may have been issued: :error.', ['error' => class_basename($e)]));

            return;
        }

        $document->document_id = $documentId;
        $document->save();

        $this->finish($document, $platform);
    }

    /**
     * Whether this run still owns the document's lock with time to spare for the insert. A lock
     * that cannot say who owns it counts as lost.
     */
    private function stillHolds(Lock $lock, CarbonImmutable $startedAt): bool
    {
        return $lock instanceof CacheLock
            && $lock->isOwnedByCurrentProcess()
            && $startedAt->diffInSeconds(now()) <= self::MAX_RUN_SECONDS;
    }

    /**
     * Reads back an issued document whose read-back failed, whatever the earlier failure was,
     * until READBACK_HOURS after it was issued; while another company or platform is configured
     * it is only skipped. After that the repair is abandoned: the row stays Issued with its Moloni id, and
     * moloni:recover no longer dispatches it.
     */
    private function repairReadBack(InvoiceDocument $document, Platform $platform, MoloniSettings $settings): void
    {
        $issuedAt = $document->issued_at ?? $document->created_at ?? now();

        if (now()->greaterThanOrEqualTo($issuedAt->copy()->addHours(self::READBACK_HOURS))) {
            $document->error_type = self::READBACK_ABANDONED;
            $document->save();

            return;
        }

        if ($platform->key() === $document->platform && $settings->companyIdOrNull() === $document->company_id) {
            $this->finish($document, $platform, announce: false);
        }
    }

    private function needsReadBack(InvoiceDocument $document): bool
    {
        return $document->status === DocumentStatus::Issued
            && $document->error_type === self::READBACK_FAILED
            && $document->document_id !== null;
    }

    /**
     * Compare-and-set to Issuing, committed before the insert: the row is re-read under a row lock
     * and the insert is abandoned when anything moved it since this run loaded it. Returns the
     * row now marked Issuing, or null.
     */
    private function markIssuing(InvoiceDocument $loaded): ?InvoiceDocument
    {
        return $loaded->getConnection()->transaction(function () use ($loaded) {
            $current = InvoiceDocument::query()->whereKey($loaded->getKey())->lockForUpdate()->first();

            if ($current === null
                || $current->status !== $loaded->status
                || $current->document_id !== null
                || $current->attempts !== $loaded->attempts) {
                return null;
            }

            $current->fill([
                'status' => DocumentStatus::Issuing,
                'customer_id' => $loaded->customer_id,
                'customer_number' => $loaded->customer_number,
                'due_at' => $loaded->due_at,
            ])->save();

            return $current;
        });
    }

    /**
     * Reads the inserted document back for its number and total. The document is issued whatever
     * the read-back says; a total, or an amount taken off a debt, that differs from the expected one
     * is flagged.
     */
    private function finish(InvoiceDocument $document, Platform $platform, bool $announce = true): void
    {
        $errorType = null;
        $errorMessage = null;

        try {
            $remote = $platform->document($document->type, (int) $document->document_id);
            $document->document_number = $remote->number;
            $total = $remote->totalCents;

            if ($total !== $document->expected_total_cents) {
                $errorType = self::TOTAL_MISMATCH;
                $errorMessage = Message::get('Moloni computed a total of :moloni instead of :expected.', [
                    'moloni' => $total === null ? '?' : number_format($total / 100, 2, '.', ''),
                    'expected' => number_format($document->expected_total_cents / 100, 2, '.', ''),
                ]);
            } elseif (($errorMessage = ReconcileDocument::appliedMismatch($document, $remote->appliedCents)) !== null) {
                // Something changed the debt between the last check and the insert: the balances differ.
                $errorType = self::TOTAL_MISMATCH;
            }
        } catch (Throwable $e) {
            $errorType = self::READBACK_FAILED;
            $errorMessage = $e instanceof MoloniException
                ? $this->message($e)
                : Message::get('The document could not be read back: :error.', ['error' => class_basename($e)]);
        }

        $document->fill([
            'status' => DocumentStatus::Issued,
            'issued_at' => $document->issued_at ?? now(),
            'error_type' => $errorType,
            'error_message' => $errorMessage === null ? null : Str::limit($errorMessage, self::MAX_ERROR_LENGTH),
        ])->save();

        if ($announce) {
            Event::dispatch(new DocumentIssued($document));
        }
    }

    /**
     * A failure before the insert. What may work later (a lost connection, an uncertain customer
     * or product write, which the resolvers find on the next attempt) is retried with backoff
     * until the row's last attempt. Giving up fails the row when nothing of it can exist in
     * Moloni (it is Pending, or this run's reconciliation found nothing); otherwise it is left
     * Unknown, keeping an ambiguous reconciliation's error when it already had one. A Pending row
     * that reissues a lost document is not proof: see unsent().
     */
    private function failBeforeInsert(InvoiceDocument $document, MoloniException $e, bool $absentInMoloni): void
    {
        $retryable = $e->isTransient() || $e->type === FailureType::Unknown;

        if ($retryable && $document->attempts < $this->tries) {
            throw $e;
        }

        $absent = $absentInMoloni || ($document->status === DocumentStatus::Pending && $this->unsent($document) === DocumentStatus::Failed);

        if (! $absent && $document->status === DocumentStatus::Unknown && $document->error_type === ReconcileDocument::AMBIGUOUS) {
            // Still unresolved: what a person must check in Moloni stays on the row.
            return;
        }

        $this->settle($document, $absent ? DocumentStatus::Failed : DocumentStatus::Unknown, $e->type->value, $this->message($e));
    }

    /**
     * What a Pending row becomes when it is given up without a lookup that answered: Failed, as
     * nothing of it was sent, unless the document it reissues may be in Moloni. That one is only
     * found through this row, so it stays live, Unknown, until it is reconciled.
     */
    private function unsent(InvoiceDocument $document): DocumentStatus
    {
        return app(ReconcileDocument::class)->mayExistAsPredecessor($document) ? DocumentStatus::Unknown : DocumentStatus::Failed;
    }

    /**
     * Nothing was sent by this run: insert_sent_at goes back to what it was before it. A document
     * never sent before is then not looked for in Moloni (where it could adopt another one) as if
     * it had been sent; one sent by an earlier run keeps its mark, as that insert may have landed.
     */
    private function backToPending(InvoiceDocument $document, ?Carbon $sentBefore): InvoiceDocument
    {
        $document->status = DocumentStatus::Pending;
        $document->insert_sent_at = $sentBefore;
        $document->save();

        return $document;
    }

    private function jobFailedMessage(?Throwable $e): string
    {
        // Other exceptions (database errors, …) may carry data in their message: only the class is kept.
        return Message::get('The issuing job failed: :error.', ['error' => $e !== null ? class_basename($e) : '?']);
    }

    private function settle(InvoiceDocument $document, DocumentStatus $status, string $errorType, string $message): void
    {
        $document->fill([
            'status' => $status,
            'error_type' => $errorType,
            'error_message' => Str::limit($message, self::MAX_ERROR_LENGTH),
        ])->save();

        Event::dispatch(new DocumentFailed($document));
    }

    /**
     * The exception's message and Moloni's error descriptions (already redacted by the connector).
     */
    private function message(MoloniException $e): string
    {
        $details = collect($e->errors)
            ->map(fn (mixed $error) => is_array($error) ? ($error['description'] ?? $error['code'] ?? null) : $error)
            ->filter(fn (mixed $detail) => is_string($detail) && $detail !== '')
            ->unique()
            ->implode('; ');

        return $details === '' ? $e->getMessage() : $e->getMessage().' '.$details;
    }
}
