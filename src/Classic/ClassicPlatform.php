<?php

namespace Noop\Moloni\Classic;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Noop\Moloni\Catalog\MoloniCatalog;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\AdoptableDocument;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\Reconciliation;
use Noop\Moloni\Data\RemoteDocument;
use Noop\Moloni\Enums\CatalogList;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\MoloniClient;

/**
 * Classic Moloni (api.moloni.pt). It holds nothing: what it works with is resolved on each call.
 */
class ClassicPlatform implements Platform
{
    public const KEY = 'classic';

    public function key(): string
    {
        return self::KEY;
    }

    public function lineTaxCents(BigDecimal $base, BigDecimal $tax): int
    {
        return $tax->toScale(2, RoundingMode::HalfUp)->getUnscaledValue()->toInt();
    }

    public function assertRequestable(string $reference, InvoiceData $invoice): void {}

    public function prepare(InvoiceDocument $document, CarbonImmutable $today): array
    {
        return app(InsertPayload::class)->for($document, $today);
    }

    public function insert(DocumentType $type, array $prepared): int
    {
        return $this->client()->insert($type, $prepared);
    }

    public function reconcile(InvoiceDocument $document, Closure $recordedElsewhere): Reconciliation
    {
        return app(Reconciler::class)->reconcile($document, $recordedElsewhere);
    }

    public function absenceProvenAfterSeconds(): int
    {
        return 0;
    }

    public function document(DocumentType $type, int $documentId): RemoteDocument
    {
        $row = $this->client()->document($documentId);
        $status = $row['status'] ?? null;

        try {
            $totalCents = MoloniClient::cents($row['net_value'] ?? null);
        } catch (MathException) {
            // Numeric for PHP only (a trailing space, say): the number and status still count.
            $totalCents = null;
        }

        return new RemoteDocument(
            number: MoloniClient::documentNumber($row),
            totalCents: $totalCents,
            cancelled: is_numeric($status) && (int) $status === 2,
        );
    }

    public function adoptable(DocumentType $type, int $documentId, int $companyId): AdoptableDocument
    {
        return app(AdoptionReader::class)->read($type, $documentId, $companyId);
    }

    public function cancel(DocumentType $type, int $documentId, string $reason): void
    {
        $this->client()->cancel($documentId, $reason);
    }

    public function hasPdfLinks(): bool
    {
        return true;
    }

    public function pdfLink(DocumentType $type, int $documentId): string
    {
        return $this->client()->pdfLink($documentId);
    }

    public function pdfBytes(DocumentType $type, int $documentId): string
    {
        return $this->client()->pdf($documentId);
    }

    public function settingsProblems(): array
    {
        return app(SettingsProblems::class)->problems();
    }

    public function listNeedsCompany(CatalogList $list): bool
    {
        return ! in_array($list, [CatalogList::Companies, CatalogList::TaxExemptions], true);
    }

    public function catalogOptions(CatalogList $list): array
    {
        return app(CatalogOptions::class)->for($list);
    }

    public function flushCatalog(): void
    {
        app(MoloniCatalog::class)->flush();
    }

    private function client(): MoloniClient
    {
        return app(MoloniClient::class);
    }
}
